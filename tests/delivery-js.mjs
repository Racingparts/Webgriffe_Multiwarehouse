import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../js/webgriffe/multiwarehouse/delivery.js', import.meta.url), 'utf8');
const handlers = {}, documentHandlers = {}, timeouts = new Map(), requests = [];
let timer = 0;
const qty = {name: 'qty', value: '1'};
const attributes = [];
const label = {textContent: 'Server label'}, detail = {textContent: 'Server detail'};
const slot = {hidden: false};
const block = {hidden: false, dataset: {product: '1', qty: '1', url: '/estimate'},
    closest: () => slot, querySelector: s => s.endsWith('__label') ? label : s.endsWith('__detail') ? detail : null};
const form = {querySelector: () => qty, querySelectorAll: s => s.includes('qty') ? [qty, ...attributes] : attributes,
    addEventListener: (name, fn) => { handlers[name] = fn; }};
const context = {URLSearchParams, console,
    document: {readyState: 'complete', getElementById: () => form, querySelectorAll: () => [block],
        addEventListener: (name, fn) => { documentHandlers[name] = fn; }},
    setTimeout: fn => { timeouts.set(++timer, fn); return timer; }, clearTimeout: id => timeouts.delete(id),
    setInterval: () => { throw Error('Polling must not be used.'); },
    fetch: (url, options) => new Promise((resolve, reject) => requests.push({url, options, resolve, reject}))};
context.window = {fetch: context.fetch, addEventListener: () => { throw Error('No page lifecycle refresh listeners.'); }};
vm.runInNewContext(source, context);
assert.equal(requests.length, 1, 'Exactly one initial AJAX request');
assert.equal(block.hidden, true);
requests.shift().resolve({ok: true, json: async () => ({status: 'estimate', label: 'Initial', detail: '1 day'})});
function flushTimers() { for (const [id, fn] of [...timeouts]) { timeouts.delete(id); fn(); } }
async function settle() { for (let i = 0; i < 8; i++) { await Promise.resolve(); } }
const event = {target: {matches: () => true}};
await settle();
assert.equal(requests.length, 0);
assert.equal(block.hidden, false);
assert.equal(label.textContent, 'Initial');
vm.runInNewContext(source, context);
assert.equal(requests.length, 0, 'Repeated initialization does not fetch again');
assert.equal(documentHandlers.visibilitychange, undefined);
handlers.input(event); flushTimers();
assert.equal(requests.length, 0, 'Unchanged values require no AJAX');
qty.value = '3'; handlers.input(event); flushTimers();
assert.equal(requests.length, 1);
assert.equal(block.hidden, true, 'Changed quantities invalidate stale dates');
assert.match(requests[0].options.body, /qty=3/);
qty.value = '4'; handlers.change(event); flushTimers();
assert.equal(requests.length, 2);
requests[0].resolve({ok: true, json: async () => ({status: 'estimate', label: 'Stale'})});
await settle(); assert.notEqual(label.textContent, 'Stale');
requests[1].resolve({ok: true, json: async () => ({status: 'estimate', label: 'Fresh', detail: '4 days'})});
await settle(); assert.equal(label.textContent, 'Fresh'); assert.equal(block.hidden, false);
assert.equal(timeouts.size, 0, 'No periodic refresh timer');
handlers.click({target: {closest: () => true}}); qty.value = '5'; flushTimers(); flushTimers();
assert.equal(requests.length, 3, 'Theme quantity button is event driven');
requests[2].reject(Error('Test failure')); await settle(); assert.equal(slot.hidden, true);
qty.value = '6'; handlers.input(event); flushTimers();
requests[3].resolve({ok: true, json: async () => ({status: 'estimate', label: 'Recovered'})});
await settle(); assert.equal(slot.hidden, false); assert.equal(block.hidden, false);
attributes.push({name: 'super_attribute[1]', value: '1'},
    {name: 'super_attribute[2]', value: '10'}, {name: 'super_attribute[3]', value: '100'});
handlers.change(event); flushTimers();
requests.at(-1).resolve({ok: true, json: async () => ({status: 'estimate', label: 'Original variant'})});
await settle();
attributes[1].value = '20';
handlers.change(event); // Capture runs before the configurable widget resets its child field.
attributes[2].value = '';
flushTimers();
assert.equal(new URLSearchParams(requests.at(-1).options.body).get(attributes[2].name), '');
requests.at(-1).resolve({ok: true, json: async () => ({status: 'choose_options', label: 'Choose a variant'})});
await settle();
const beforeReselect = requests.length;
attributes[2].value = '100';
handlers.change(event); flushTimers();
assert.equal(requests.length, beforeReselect + 1, 'Reselecting a reset dependent option must fetch again');
assert.equal(new URLSearchParams(requests.at(-1).options.body).get(attributes[2].name), '100');
requests.at(-1).resolve({ok: true, json: async () => ({status: 'estimate', label: 'New variant'})});
await settle();
assert.equal(label.textContent, 'New variant');
assert.equal(block.hidden, false);
handlers.change(event); flushTimers();
assert.equal(requests.length, beforeReselect + 1, 'An unchanged final variant remains deduplicated');
const checkbox = {name: 'bundle_option[10][]', type: 'checkbox', value: '101', checked: false};
const secondCheckbox = {name: 'bundle_option[10][]', type: 'checkbox', value: '102', checked: true};
const multi = {name: 'bundle_option[20][]', multiple: true,
    options: [{value: '201', selected: true}, {value: '202', selected: true}, {value: '203', selected: true, disabled: true}]};
const componentQty = {name: 'bundle_selection_qty[101]', value: '3'};
attributes.push(checkbox, secondCheckbox, multi, componentQty,
    {name: 'bundle_option_qty[10]', value: '99', disabled: true}, {name: 'options[30]', type: 'file', value: 'must-not-send'});
handlers.change(event); flushTimers();
let serialized = new URLSearchParams(requests.at(-1).options.body);
assert.deepEqual(serialized.getAll(checkbox.name), ['102'], 'Unchecked choices omitted');
assert.deepEqual(serialized.getAll(multi.name), ['201', '202'], 'Multiple selected values preserved');
assert.equal(serialized.get(componentQty.name), '3');
assert.equal(serialized.has('bundle_option_qty[10]'), false, 'Disabled quantities omitted');
assert.equal(serialized.has('options[30]'), false, 'Files never sent to estimation');
const beforeCheck = requests.length;
checkbox.checked = true; handlers.change(event); flushTimers();
assert.equal(requests.length, beforeCheck + 1, 'Checked state is part of the signature');
serialized = new URLSearchParams(requests.at(-1).options.body);
assert.deepEqual(serialized.getAll(checkbox.name), ['101', '102']);
// Model both load-handler orderings: Amasty before and after the delivery handler.
for (const amastyFirst of [true, false]) {
    const listeners = {}, pending = [], calls = [];
    const variant = {name: 'super_attribute[92]', value: '', disabled: false};
    const testQty = {name: 'qty', value: '1'};
    const testBlock = {dataset: {product: '2', url: '/estimate'}, closest: () => null};
    const testForm = {
        querySelector: selector => selector.includes('super_attribute') ? variant : testQty,
        querySelectorAll: selector => selector.includes('qty') ? [testQty, variant] : [variant],
        addEventListener: () => {}
    };
    const testDocument = {readyState: 'loading', getElementById: () => testForm,
        querySelectorAll: () => [testBlock], addEventListener: (name, fn) => {listeners[name] = fn;}};
    const testContext = {URLSearchParams, document: testDocument,
        setTimeout: fn => {pending.push(fn);}, clearTimeout: () => {},
        fetch: (url, options) => {calls.push(options); return new Promise(() => {});}};
    testContext.window = {fetch: testContext.fetch, addEventListener: (name, fn, options) => {
        assert.equal(name, 'load', 'Only initial load may defer variant initialization');
        assert.equal(options.once, true);
        listeners.load = fn;
    }};
    vm.runInNewContext(source, testContext);
    testDocument.readyState = 'interactive';
    listeners.DOMContentLoaded();
    assert.equal(calls.length, 0, 'No request before Amasty load-time preselection');
    testDocument.readyState = 'complete';
    if (amastyFirst) {variant.value = '34231';}
    listeners.load();
    if (!amastyFirst) {variant.value = '34231';}
    assert.equal(calls.length, 0, 'Wait for all synchronous load handlers');
    pending.splice(0).forEach(fn => fn());
    assert.equal(calls.length, 1);
    assert.equal(new URLSearchParams(calls[0].body).get(variant.name), '34231');
    vm.runInNewContext(source, testContext);
    assert.equal(calls.length, 1, 'Late/repeated initialization does not duplicate the request');
}
console.log('PASS: single initial AJAX, load-time preselection, dependent-option reset/reselection, no lifecycle/periodic refresh, deduplication, stale responses, quantity buttons and failure recovery.');
