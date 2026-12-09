(() => {
    const form = document.getElementById('bookingForm');
    if (!form) return;
    const wrapper = document.getElementById('summaryWrapper');
    const header = document.getElementById('drawerHeader');
    const bar = document.getElementById('summaryMobileBar');
    const content = document.getElementById('booking-summary-content');
    const mobilePay = document.getElementById('mobilePayBtn');
    const desktopPay = document.getElementById('submitBtn');
    const message = document.getElementById('checkoutMessage');
    const mobile = matchMedia('(max-width: 1024px)');
    let due = 0, sending = false, startY = 0, startOffset = 0, dragging = false, moved = false, lastTouch = -1000;
    const money = amount => '₱' + Number(amount).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const height = () => bar.getBoundingClientRect().height;
    function measure() {
        if (mobile.matches) document.body.style.setProperty('--booking-bar-height', Math.ceil(height()) + 'px');
    }
    function sync() {
        const expanded = mobile.matches && wrapper.classList.contains('expanded');
        header.setAttribute('aria-expanded', String(expanded));
        content.inert = mobile.matches && !expanded;
        document.body.classList.toggle('booking-summary-open', expanded);
        document.getElementById('summaryToggleHint').textContent = expanded ? 'Hide details' : 'View details';
        measure();
    }
    function close() { wrapper.classList.remove('expanded'); sync(); }
    function update() {
        const final = currentStep === totalSteps;
        mobilePay.disabled = sending || (final && !window.reservaStayValid);
        desktopPay.disabled = sending || (final && !window.reservaStayValid);
        document.getElementById('mobilePayText').textContent = sending ? 'Opening secure checkout…' : final ? 'Pay Now · ' + money(due) : 'Continue';
        if (final && !window.reservaStayValid && !sending) message.textContent = 'Check your dates and availability before paying.';
        else if (message.textContent === 'Check your dates and availability before paying.') message.textContent = '';
        if (document.getElementById('terms').checked && message.textContent === 'Review and accept the booking policy before paying.') message.textContent = '';
        sync();
    }
    window.bookingCheckout = {update, setDue(amount) { due = amount; update(); }};
    form.noValidate = true;
    header.addEventListener('click', () => {
        if (performance.now() - lastTouch < 500) return;
        wrapper.classList.toggle('expanded'); sync();
    });
    header.addEventListener('touchstart', event => {
        if (!mobile.matches) return;
        startY = event.touches[0].clientY;
        startOffset = wrapper.classList.contains('expanded') ? 0 : Math.max(0, wrapper.offsetHeight - height());
        dragging = true; moved = false; wrapper.style.transition = 'none';
    }, {passive: true});
    header.addEventListener('touchmove', event => {
        if (!dragging) return;
        const delta = event.touches[0].clientY - startY;
        moved ||= Math.abs(delta) > 5;
        event.preventDefault();
        const offset = Math.max(0, Math.min(wrapper.offsetHeight - height(), startOffset + delta));
        wrapper.style.transform = `translateX(-50%) translateY(${offset}px)`;
    }, {passive: false});
    header.addEventListener('touchend', event => {
        if (!dragging) return;
        dragging = false; lastTouch = performance.now();
        const delta = event.changedTouches[0].clientY - startY;
        if (Math.abs(delta) > 30) wrapper.classList.toggle('expanded', delta < 0);
        else if (!moved) wrapper.classList.toggle('expanded');
        wrapper.style.transform = ''; wrapper.style.transition = ''; sync();
    });
    header.addEventListener('touchcancel', () => { dragging = false; wrapper.style.transform = ''; wrapper.style.transition = ''; sync(); });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && wrapper.classList.contains('expanded')) { close(); header.focus(); }
    });
    mobilePay.addEventListener('click', () => {
        if (sending) return;
        message.textContent = '';
        if (currentStep < totalSteps) { close(); changeStep(1); update(); return; }
        form.requestSubmit(desktopPay);
    });
    form.addEventListener('submit', event => {
        if (sending) { event.preventDefault(); return; }
        for (const step of [1, 2, 3]) {
            if (!validateStep(step)) { event.preventDefault(); close(); goToStep(step); update(); return; }
        }
        const invalid = Array.from(form.elements).find(el => el.willValidate && !el.validity.valid);
        if (invalid) {
            event.preventDefault();
            const step = Number(invalid.closest('.bk-step')?.id.replace('step-', '') || 5);
            close(); goToStep(step);
            message.textContent = invalid.id === 'terms' ? 'Review and accept the booking policy before paying.' : 'Please complete the highlighted booking details.';
            invalid.reportValidity(); invalid.focus();
            measure(); return;
        }
        sending = true;
        desktopPay.classList.add('loading');
        document.getElementById('btn-text').textContent = 'Opening secure checkout…';
        update();
    });
    form.addEventListener('input', () => queueMicrotask(update));
    form.addEventListener('change', () => queueMicrotask(update));
    const quote = document.getElementById('stay_quote');
    if (quote) new MutationObserver(update).observe(quote, {childList: true, subtree: true, characterData: true});
    new ResizeObserver(measure).observe(bar);
    mobile.addEventListener('change', () => { wrapper.style.transform = ''; sync(); });
    window.visualViewport?.addEventListener('resize', sync);
    window.addEventListener('pageshow', () => { sending = false; desktopPay.classList.remove('loading'); update(); });
    try { updateSummary(); } catch (_) { update(); }
})();
