(() => {
    'use strict';
    const picker = document.querySelector('[data-amenity-picker]');
    if (picker) {
        const search = picker.querySelector('[data-amenity-search]');
        const label = picker.querySelector('[data-amenity-search-label]');
        const select = picker.querySelector('select');
        const results = document.querySelector('[data-amenity-search-results]');
        const options = [...select.options].slice(1);
        label.hidden = false;
        search.addEventListener('input', () => {
            const words = search.value.trim().toLowerCase().split(/\s+/);
            const matches = options.filter(option => words.every(word => option.textContent.toLowerCase().includes(word)));
            const previous = select.value;
            select.replaceChildren(new Option('Select a checked-in guest', ''), ...matches);
            select.value = matches.some(option => option.value === previous) ? previous : matches.length === 1 ? matches[0].value : '';
            results.hidden = !search.value.trim();
            results.textContent = matches.length ? String(matches.length) + ' matching bookings' : 'No matching checked-in bookings.';
        });
    }

    const form = document.querySelector('[data-amenity-add]');
    if (!form) return;
    const item = form.querySelector('[data-amenity-item]');
    const qty = form.querySelector('[data-amenity-qty]');
    const total = form.querySelector('[data-amenity-total]');
    const balance = form.querySelector('[data-amenity-balance]');
    const cents = form.querySelector('[data-amenity-cents]');
    const button = form.querySelector('[data-amenity-charge]');
    const money = new Intl.NumberFormat('en-PH', {style: 'currency', currency: 'PHP'});
    const update = () => {
        const q = amenityQuotes[item.value];
        const n = Number(qty.value);
        qty.max = q ? String(q.max_qty) : '10';
        if (!q || !Number.isInteger(n) || n < 1 || n > Number(qty.max)) {
            cents.value = '';
            total.textContent = q ? 'Choose a quantity from 1 to ' + qty.max + '.' : 'Choose an item to see its total.';
            balance.textContent = '';
            button.disabled = true;
            button.textContent = 'Add charge to booking';
            return;
        }
        const base = q.subtotal_cents * n;
        const amount = base + Math.round(base * q.tax_rate);
        cents.value = amount;
        total.textContent = 'New charge: ' + money.format(amount / 100) + ' (' + n + ' × ' + money.format(q.unit_price) + (q.periods > 1 ? ' × ' + q.periods + ' periods' : '') + (q.tax_rate > 0 ? ', tax included' : '') + ').';
        balance.textContent = 'Balance after charge: ' + money.format((Number(form.dataset.currentBalance) + amount) / 100);
        button.disabled = false;
        button.textContent = 'Add ' + money.format(amount / 100) + ' to booking';
    };
    item.addEventListener('change', update);
    qty.addEventListener('input', update);
    form.addEventListener('submit', event => {
        if (form.dataset.submitting) { event.preventDefault(); return; }
        update();
        if (!cents.value) { event.preventDefault(); return; }
        form.dataset.submitting = '1';
        button.disabled = true;
        button.textContent = 'Adding charge…';
    });
    window.addEventListener('pageshow', () => { delete form.dataset.submitting; update(); });
    update();
})();
