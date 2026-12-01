import {spawn} from 'node:child_process';
import {readFile, writeFile} from 'node:fs/promises';
const data = JSON.parse(await readFile('public/var/tmp/wgmulti-delivery-bundle.json', 'utf8'));
const port = 9398, sockets = [];
const chrome = spawn('google-chrome', ['--headless', '--no-sandbox', '--disable-gpu', '--remote-debugging-port=' + port,
    '--user-data-dir=/tmp/wgmulti-bundle-chrome-' + Date.now(), 'about:blank'], {stdio: 'ignore'});
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function connect(url) {
    const socket = new WebSocket(url); sockets.push(socket);
    await new Promise(resolve => socket.addEventListener('open', resolve, {once: true}));
    let id = 0; const pending = new Map();
    socket.addEventListener('message', event => {
        const r = JSON.parse(event.data), task = pending.get(r.id);
        if (task) { pending.delete(r.id); r.error ? task.reject(r.error) : task.resolve(r.result); }
    });
    return (method, params = {}) => new Promise((resolve, reject) => {
        pending.set(++id, {resolve, reject}); socket.send(JSON.stringify({id, method, params}));
    });
}
let browser;
try {
    let version;
    for (let i = 0; i < 100; i++) {
        try { version = await fetch('http://127.0.0.1:' + port + '/json/version').then(r => r.json()); break; } catch { await sleep(100); }
    }
    if (!version) { throw Error('Chrome did not start'); }
    browser = await connect(version.webSocketDebuggerUrl);
    const {targetId} = await browser('Target.createTarget', {url: 'about:blank'});
    const call = await connect('ws://127.0.0.1:' + port + '/devtools/page/' + targetId);
    async function evaluate(expression) {
        const r = await call('Runtime.evaluate', {expression, awaitPromise: true, returnByValue: true});
        if (r.exceptionDetails) { throw Error(JSON.stringify(r.exceptionDetails)); }
        return r.result.value;
    }
    async function waitFor(expression, label) {
        for (let i = 0; i < 100; i++) { if (await evaluate(expression)) { return; } await sleep(200); }
        throw Error(label + ': ' + JSON.stringify(await evaluate('({text:document.querySelector("[data-wgmulti-delivery]")?.textContent,responses:window.deliveryResponses})')));
    }
    async function expectDays(min, max) {
        await waitFor(`window.deliveryResponses?.at(-1)?.result.min_days === ${min} && window.deliveryResponses.at(-1).result.max_days === ${max} && !document.querySelector('[data-wgmulti-delivery]').hidden`, 'Expected ' + min + '-' + max + ' days');
    }
    async function setField(name, value) {
        const before = await evaluate('window.deliveryResponses.length');
        await evaluate(`(()=>{const e=document.querySelector(${JSON.stringify('[name="' + name + '"]')});if(!e)throw Error('Missing ${name}');e.value=${JSON.stringify(value)};e.dispatchEvent(new Event('change',{bubbles:true}));})()`);
        await waitFor(`window.deliveryResponses.length > ${before}`, 'Changed field request');
    }
    await call('Page.enable');
    await call('Emulation.setDeviceMetricsOverride', {width: 1366, height: 900, deviceScaleFactor: 1, mobile: false});
    await call('Page.addScriptToEvaluateOnNewDocument', {source: `(()=>{const original=fetch;window.deliveryResponses=[];window.fetch=function(input,options){return original.call(this,input,options).then(async response=>{if(String(input).includes('/wgmulti/delivery/estimate')){window.deliveryResponses.push({body:options.body,result:await response.clone().json()});}return response;});};})()`});
    await call('Page.navigate', {url: 'https://dev.lmsperformance.eu/catalog/product/view/id/' + data.parent + '/'});
    await waitFor(`document.readyState === 'complete' && document.querySelector('[data-wgmulti-delivery]')?.dataset.initialized === '1' && window.deliveryResponses.length === 1`, 'Initial bundle request');
    if (await evaluate('window.deliveryResponses[0].result.status') !== 'choose_options') { throw Error('Missing bundle choices must not promise a date'); }
    await setField(`bundle_option[${data.select}]`, String(data.selections[data.select][data.a]));
    await expectDays(1, 2);
    await setField('qty', '3'); await expectDays(5, 7);
    await setField('qty', '1'); await expectDays(1, 2);
    const checkbox = data.selections[data.checkbox][data.a];
    await evaluate(`document.querySelector('[name="bundle_option[${data.checkbox}][]"][value="${checkbox}"]').click()`);
    await expectDays(5, 7);
    await evaluate(`document.querySelector('[name="bundle_option[${data.checkbox}][]"][value="${checkbox}"]').click()`);
    await expectDays(1, 2);
    await evaluate(`(()=>{const e=document.querySelector('[name="bundle_option[${data.multi}][]"]');for(const o of e.options)o.selected=true;e.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    await expectDays(3, 5);
    const selected = await evaluate(`new URLSearchParams(window.deliveryResponses.at(-1).body).getAll('bundle_option[${data.multi}][]').filter(Boolean)`);
    if (selected.length !== 2) { throw Error('Multi-select did not serialize both components'); }
    await evaluate(`(()=>{const e=document.querySelector('[name="bundle_option[${data.multi}][]"]');for(const o of e.options)o.selected=false;e.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    await expectDays(1, 2);
    await evaluate(`document.querySelector('[name="bundle_option[${data.radio}]"][value="${data.selections[data.radio][data.b]}"]').click()`);
    await expectDays(3, 5);
    await setField(`bundle_selection_qty[${data.selections[data.select][data.a]}]`, '3');
    await expectDays(5, 7);
    const count = await evaluate('window.deliveryResponses.length');
    await evaluate(`document.dispatchEvent(new Event('visibilitychange'));window.dispatchEvent(new Event('pageshow'));`);
    await sleep(700);
    if (await evaluate('window.deliveryResponses.length') !== count) { throw Error('Lifecycle event triggered a request'); }
    const textField = await evaluate(`document.querySelector('input[type="text"][name^="options["]')?.name`);
    if (textField) {
        await setField(`bundle_option[${data.select}]`, String(data.selections[data.select][data.b]));
        await waitFor(`window.deliveryResponses.at(-1).result.status === 'choose_options'`, 'Conditional field required');
        await setField(textField, 'Fixture text');
        await expectDays(3, 5);
    }
    for (const width of [1366, 390]) {
        await call('Emulation.setDeviceMetricsOverride', {width, height: 900, deviceScaleFactor: 1, mobile: width < 600});
        await evaluate(`document.querySelector('[data-wgmulti-delivery]').scrollIntoView({block:'center'})`);
        await sleep(400);
        const box = await evaluate(`(()=>{const b=document.querySelector('[data-wgmulti-delivery]'),r=b.getBoundingClientRect();return {left:r.left,right:r.right,viewport:innerWidth,visible:!b.hidden,underCart:!!b.closest('.add-to-cart'),count:document.querySelectorAll('[data-wgmulti-delivery]').length};})()`);
        if (!box.visible || !box.underCart || box.count !== 1 || box.left < 0 || box.right > box.viewport + 1) { throw Error('Invalid bundle layout: ' + JSON.stringify(box)); }
        const shot = await call('Page.captureScreenshot', {format: 'png'});
        await writeFile('/tmp/wgmulti-bundle-' + width + '.png', Buffer.from(shot.data, 'base64'));
    }
    console.log('PASS: bundle select/checkbox/radio/multiselect, parent/component quantities, shared stock, lifecycle and desktop/mobile placement.');
} finally {
    if (browser) { try { await browser('Browser.close'); } catch {} }
    sockets.forEach(socket => socket.close()); chrome.kill();
}
