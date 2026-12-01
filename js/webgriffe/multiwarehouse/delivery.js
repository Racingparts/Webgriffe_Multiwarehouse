(function () {
    'use strict';
    function init(block) {
        var form = document.getElementById('product_addtocart_form');
        var slot = block.closest('[data-wgmulti-delivery-slot]');
        if (block.dataset.initialized) { return; }
        if (!form || !window.fetch) { if (slot) { slot.hidden = true; } return; }
        // Product widgets may initialize selections and quantities in later load handlers.
        if (document.readyState !== 'complete' && form.querySelector('[name^="super_attribute["], [name^="bundle_option["]')) {
            window.addEventListener('load', function () { setTimeout(function () { init(block); }, 0); }, {once: true});
            return;
        }
        block.dataset.initialized = '1';
        var sequence = 0, timer;
        var fields = '[name="qty"], [name^="super_attribute["]';
        if (form.querySelector('[name^="bundle_option["]')) {
            fields += ', [name^="bundle_option["], [name^="bundle_option_qty["], [name^="bundle_selection_qty["], [name^="options["]';
        }
        function getData() {
            var data = new URLSearchParams();
            form.querySelectorAll(fields).forEach(function (field) {
                if (field.disabled || field.type === 'file' || (/^(checkbox|radio)$/.test(field.type) && !field.checked)) { return; }
                if (field.multiple && field.options) {
                    Array.prototype.forEach.call(field.options, function (option) {
                        if (option.selected && !option.disabled) { data.append(field.name, option.value); }
                    });
                } else { data.append(field.name, field.value); }
            });
            if (!data.has('qty')) { data.set('qty', '1'); }
            return data;
        }
        function getSignature() { return getData().toString(); }
        var signature = getSignature();
        function refresh() {
            // Dependent selects may change after the capturing input/change handler.
            signature = getSignature();
            var request = ++sequence;
            block.hidden = true;
            if (slot) { slot.hidden = false; }
            var data = getData();
            data.set('product', block.dataset.product);
            fetch(block.dataset.url, {method: 'POST', credentials: 'omit', cache: 'no-store',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'}, body: data.toString()})
                .then(function (response) { if (!response.ok) { throw new Error('Unavailable'); } return response.json(); })
                .then(function (result) {
                    if (request !== sequence) { return; }
                    if (result.status !== 'estimate' && result.status !== 'choose_options') {
                        if (slot) { slot.hidden = true; }
                        return;
                    }
                    block.querySelector('.wgmulti-delivery__label').textContent = result.label || '';
                    block.querySelector('.wgmulti-delivery__detail').textContent = result.detail || '';
                    var notice = block.querySelector('.wgmulti-delivery__notice');
                    if (notice) { notice.hidden = result.status !== 'estimate'; }
                    block.hidden = false;
                }).catch(function () { if (request === sequence) { block.hidden = true; if (slot) { slot.hidden = true; } } });
        }
        function schedule() {
            var next = getSignature();
            if (next === signature) { return; }
            signature = next;
            ++sequence;
            block.hidden = true;
            if (slot) { slot.hidden = false; }
            clearTimeout(timer);
            timer = setTimeout(refresh, 180);
        }
        function changed(event) {
            if (event.target.matches(fields)) { schedule(); }
        }
        form.addEventListener('change', changed, true);
        form.addEventListener('input', changed, true);
        // These theme widgets change values without emitting native input events.
        form.addEventListener('click', function (event) {
            if (event.target.closest('.qty_inc, .qty_dec, [id^="amconf-image-"], [onclick*="clearConfig"]')) {
                setTimeout(schedule, 0);
            }
        }, true);
        form.addEventListener('reset', function () { setTimeout(schedule, 0); });
        refresh();
    }
    function ready() { document.querySelectorAll('[data-wgmulti-delivery]').forEach(init); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', ready); } else { ready(); }
}());
