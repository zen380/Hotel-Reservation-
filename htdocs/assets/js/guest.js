// Guest presentation and accessibility only; existing forms and APIs own state.
document.addEventListener('DOMContentLoaded', () => {
    const header = document.querySelector('.guest-header');
    const updateHeader = () => header?.classList.toggle('is-scrolled', window.scrollY > 24);
    updateHeader();
    window.addEventListener('scroll', updateHeader, { passive: true });
    document.getElementById('guest-inquiry')?.addEventListener('submit', event => {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        const body = `From: ${data.get('name')}\nEmail: ${data.get('email')}\n\n${data.get('message')}`;
        location.href = `mailto:${form.dataset.email}?subject=${encodeURIComponent('RESERVA guest inquiry')}&body=${encodeURIComponent(body)}`;
    });
    const menu = document.querySelector('.guest-menu');
    const menuTrigger = menu?.querySelector('summary');
    const explore = document.querySelector('.guest-explore');
    const exploreTrigger = explore?.querySelector('summary');
    const closeExplore = () => { if (explore) explore.open = false; };
    explore?.addEventListener('toggle', () => {
        exploreTrigger.setAttribute('aria-expanded', String(explore.open));
        if (explore.open) { closeMenu(); notifications?.classList.remove('show'); }
    });
    explore?.querySelectorAll('a').forEach(link => link.addEventListener('click', closeExplore));
    const notifications = document.getElementById('notifDropdown');
    const bell = document.getElementById('notifBtn');
    const closeMenu = () => { if (menu) menu.open = false; };
    menu?.addEventListener('toggle', () => {
        menuTrigger.setAttribute('aria-expanded', String(menu.open));
        if (menu.open) { closeExplore(); notifications?.classList.remove('show'); }
    });
    document.addEventListener('click', event => {
        if (menu && !menu.contains(event.target)) closeMenu();
        if (explore && !explore.contains(event.target)) closeExplore();
    });
    menu?.querySelectorAll('a').forEach(link => link.addEventListener('click', closeMenu));
    document.querySelector('[data-guest-notifications]')?.addEventListener('click', event => {
        event.stopPropagation();
        closeMenu();
        window.toggleNotifications?.();
    });

    if (notifications && bell) {
        bell.setAttribute('aria-controls', 'notifDropdown');
        bell.setAttribute('aria-expanded', 'false');
        notifications.setAttribute('role', 'dialog');
        notifications.setAttribute('aria-label', 'Notifications');
        notifications.setAttribute('tabindex', '-1');
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'guest-notification-close';
        close.textContent = 'Close';
        close.addEventListener('click', () => {
            notifications.classList.remove('show');
            bell.focus();
        });
        notifications.querySelector('.notif-footer')?.prepend(close);
        const viewAll = notifications.querySelector('.notif-footer-link');
        if (viewAll) {
            viewAll.textContent = 'View all notifications';
            viewAll.href = '#notifications';
            viewAll.addEventListener('click', event => {
                event.preventDefault();
                notifications.classList.toggle('guest-notifications-expanded');
                viewAll.textContent = notifications.classList.contains('guest-notifications-expanded') ? 'Show compact view' : 'View all notifications';
            });
        }
        let wasOpen = false;
        const updateNotifications = () => {
            const open = notifications.classList.contains('show');
            bell.setAttribute('aria-expanded', String(open));
            if (open && !wasOpen) { closeMenu(); closeExplore(); notifications.focus(); }
            wasOpen = open;
            notifications.querySelectorAll('.notif-row').forEach(row => {
                if (row.dataset.keyboardReady) return;
                row.dataset.keyboardReady = 'true';
                row.tabIndex = 0;
                row.setAttribute('role', 'link');
                row.addEventListener('keydown', event => {
                    if (event.target === row && (event.key === 'Enter' || event.key === ' ')) {
                        event.preventDefault(); row.click();
                    }
                });
            });
        };
        new MutationObserver(updateNotifications).observe(notifications, {attributes: true, attributeFilter: ['class'], childList: true, subtree: true});
        updateNotifications();
    }

    const guestTrigger = document.getElementById('guestSelectorTrigger');
    guestTrigger?.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); guestTrigger.click(); }
    });
    const guestPopover = document.getElementById('guestPopover');
    if (guestPopover) new MutationObserver(() => guestTrigger?.setAttribute('aria-expanded', String(getComputedStyle(guestPopover).display !== 'none' && getComputedStyle(guestPopover).visibility !== 'hidden'))).observe(guestPopover, {attributes: true});
    document.querySelectorAll('.guest-availability .guest-controls button').forEach(button => {
        button.setAttribute('aria-label', `${button.classList.contains('btn-guest-minus') ? 'Decrease' : 'Increase'} ${button.dataset.target}`);
    });
    document.querySelectorAll('.guest-availability input[name="check_in"], .guest-availability input[name="check_out"]').forEach(input => {
        if (input._flatpickr?.altInput) input._flatpickr.altInput.setAttribute('aria-label', input.name === 'check_in' ? 'Check-in date' : 'Check-out date');
    });
    document.querySelectorAll('.guest-surround .faq-question, .guest-hub .gp-section-header[role="button"]').forEach(control => {
        control.tabIndex = 0;
        control.setAttribute('role', 'button');
        const update = () => control.setAttribute('aria-expanded', String(control.classList.contains('faq-question') ? control.parentElement.classList.contains('open') : !control.parentElement.classList.contains('collapsed')));
        update();
        control.addEventListener('click', update);
        control.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); control.click(); }
        });
    });
    // On phones, the same table data becomes labelled transaction rows.
    document.querySelectorAll('.guest-history, .guest-hub .gp-pay-table').forEach(table => {
        const headings = Array.from(table.querySelectorAll('thead th'), th => th.textContent.trim());
        table.querySelectorAll('tbody tr').forEach(row => Array.from(row.cells).forEach((cell, index) => cell.dataset.label = headings[index] || 'Details'));
    });
    document.querySelectorAll('.guest-hub #gpFilterTabs .gp-filter-tab').forEach(tab => {
        tab.removeAttribute('role');
        tab.setAttribute('aria-pressed', String(tab.classList.contains('active')));
        tab.addEventListener('click', () => {
            document.querySelectorAll('#gpFilterTabs .gp-filter-tab').forEach(item => item.setAttribute('aria-pressed', String(item.classList.contains('active'))));
        });
    });
    document.getElementById('gpFilterTabs')?.setAttribute('role', 'group');
    document.getElementById('gpFilterTabs')?.setAttribute('aria-label', 'Filter bookings');
    ['paySearch', 'payDateStart', 'payDateEnd'].forEach((id, i) => document.getElementById(id)?.setAttribute('aria-label', ['Search payments', 'Payment start date', 'Payment end date'][i]));

    const guided = document.getElementById('guidedRequestModal');
    const reviewButton = document.getElementById('guest-review-request');
    const editButton = document.getElementById('guest-edit-request');
    const submitButton = document.getElementById('guest-submit-request');
    const review = document.getElementById('guest-request-review');
    const form = guided?.querySelector('form');
    let sendingRequest = false;
    form?.addEventListener('submit', event => {
        if (sendingRequest) { event.preventDefault(); return; }
        if (submitButton?.hidden || !(document.getElementById('guidedServiceId')?.value || document.getElementById('guidedAddonId')?.value)) {
            event.preventDefault();
            reviewButton?.click();
        } else {
            sendingRequest = true;
            submitButton.disabled = true;
            editButton.disabled = true;
            submitButton.textContent = 'Sending request…';
        }
    });
    const syncServiceChoices = () => {
        guided?.querySelectorAll('.guided-cat-card, .guided-chip, .guided-priority-card').forEach(choice => {
            choice.setAttribute('aria-pressed', String(choice.classList.contains('active')));
        });
    };
    guided?.querySelectorAll('.guided-priority-card').forEach(choice => {
        choice.tabIndex = 0;
        choice.setAttribute('role', 'button');
        choice.addEventListener('keydown', event => {
            if (event.target === choice && (event.key === 'Enter' || event.key === ' ')) {
                event.preventDefault(); choice.click();
            }
        });
    });
    if (guided) {
        syncServiceChoices();
        new MutationObserver(syncServiceChoices).observe(guided, {childList: true, subtree: true, attributes: true, attributeFilter: ['class']});
    }
    const fields = form ? Array.from(form.querySelector('.guided-form-body').children).filter(child => child.tagName !== 'INPUT' && child !== review) : [];
    const editRequest = () => {
        fields.forEach(field => field.hidden = field.id === 'guidedPaidFields' && !document.getElementById('guidedAddonId')?.value);
        if (review) review.hidden = true;
        if (reviewButton) reviewButton.hidden = false;
        if (editButton) editButton.hidden = true;
        if (submitButton) submitButton.hidden = true;
    };
    editButton?.addEventListener('click', () => { editRequest(); guided.querySelector('.guided-form-body').scrollTop = 0; guided.querySelector('.guided-cat-card.active')?.focus(); });
    reviewButton?.addEventListener('click', () => {
        if (!form.reportValidity()) return;
        if (!(document.getElementById('guidedServiceId').value || document.getElementById('guidedAddonId')?.value)) {
            const error = document.getElementById('guidedServiceError');
            error.hidden = false;
            error.textContent = 'Please choose a service before reviewing your request.';
            error.scrollIntoView({block: 'nearest'});
            guided.querySelector('.guided-chip')?.focus();
            return;
        }
        review.replaceChildren();
        const heading = document.createElement('h4');
        heading.textContent = 'Review your request';
        review.append(heading);
        window.updateGuidedPaidTotal?.();
        if (document.getElementById('guidedAddonId')?.value && !document.getElementById('guidedQuotedCents')?.value) return;
        const data = [
            ['Stay', document.getElementById('guidedStayLabel')?.textContent],
            ['Service', document.getElementById('guidedSubType')?.value],
            ['Charge', document.getElementById('guidedAddonId')?.value ? document.getElementById('guidedPaidSummary')?.textContent : 'No additional charge for this catalog service'],
            ['Category', document.getElementById('selectedCatBadge')?.textContent],
            ['Priority', document.getElementById('guidedPriority')?.value],
            ['Response', document.getElementById('sumSlaTitle')?.textContent],
            ['Notes', form.querySelector('[name="notes"]')?.value || 'No additional notes']
        ];
        data.forEach(([label, value]) => {
            const p = document.createElement('p');
            const strong = document.createElement('strong');
            strong.textContent = label + ': ';
            p.append(strong, document.createTextNode(value || ''));
            review.append(p);
        });
        fields.forEach(field => field.hidden = true);
        review.hidden = false;
        reviewButton.hidden = true;
        editButton.hidden = false;
        submitButton.hidden = false;
        submitButton.focus();
    });
    if (guided) new MutationObserver(() => {
        if (guided.style.display === 'none') editRequest();
    }).observe(guided, {attributes: true, attributeFilter: ['style']});

    const returnFocus = new Map();
    let activeDialog = null;
    const overlays = Array.from(document.querySelectorAll('.guest-hub .gp-drawer-overlay, .guest-hub #guidedRequestModal'));
    const syncDialogs = () => {
        const visible = overlays.filter(el => el.id === 'guidedRequestModal' ? el.style.display === 'flex' : el.classList.contains('active'));
        const next = visible.find(el => el.id === 'guidedRequestModal') || visible[visible.length - 1] || null;
        if (next === activeDialog) return;
        if (next) {
            const restoring = activeDialog && returnFocus.get(activeDialog);
            if (!restoring || !next.contains(restoring)) returnFocus.set(next, document.activeElement);
            activeDialog = next;
            next.setAttribute('role', 'dialog');
            next.setAttribute('aria-modal', 'true');
            next.setAttribute('aria-label', next.id === 'guidedRequestModal' ? 'Request guest service' : 'Reservation details');
            next.tabIndex = -1;
            if (restoring && next.contains(restoring)) restoring.focus();
            else next.focus();
        } else {
            const previousFocus = returnFocus.get(activeDialog);
            activeDialog = null;
            document.body.style.overflow = '';
            previousFocus?.focus();
        }
    };
    overlays.forEach(el => new MutationObserver(syncDialogs).observe(el, {attributes: true, attributeFilter: ['class', 'style']}));
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            if (explore?.open) { closeExplore(); exploreTrigger.focus(); }
            if (menu?.open) { closeMenu(); menuTrigger.focus(); }
            if (notifications?.classList.contains('show')) { notifications.classList.remove('show'); bell.focus(); }
            if (guided?.style.display === 'flex') window.closeGuidedModal?.();
        }
        const scope = activeDialog || (notifications?.classList.contains('show') ? notifications : null) || (menu?.open ? menu : null);
        if (event.key !== 'Tab' || !scope) return;
        const items = Array.from(scope.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex="0"]')).filter(el => !el.disabled && el.getClientRects().length);
        if (!items.length) return;
        const first = items[0], last = items[items.length - 1];
        if (event.shiftKey && (document.activeElement === first || document.activeElement === scope)) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
    if (new URLSearchParams(location.search).get('msg') === 'service_request_sent') document.getElementById('guest-services')?.scrollIntoView({behavior: 'instant'});
});
