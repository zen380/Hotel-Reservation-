/* Navigation for the existing room forms; submission and photo endpoints are unchanged. */
(() => {
    const modal = document.getElementById('editRoomModal');
    if (!modal) return;
    const tabs = [...modal.querySelectorAll('.room-editor-tab')];
    const panels = [...modal.querySelectorAll('[role="tabpanel"]')];
    const body = modal.querySelector('.modal-body-scroll');
    const select = (tab, focus = false) => {
        tabs.forEach(button => {
            const active = button === tab;
            button.setAttribute('aria-selected', String(active));
            button.tabIndex = active ? 0 : -1;
        });
        panels.forEach(panel => panel.hidden = panel.id !== tab.getAttribute('aria-controls'));
        body.scrollTop = 0;
        if (focus) tab.focus();
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => select(tab));
        tab.addEventListener('keydown', event => {
            let next;
            if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
            if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
            if (event.key === 'Home') next = 0;
            if (event.key === 'End') next = tabs.length - 1;
            if (next !== undefined) { event.preventDefault(); select(tabs[next], true); }
        });
    });
    modal.addEventListener('invalid', event => {
        const panel = event.target.closest('[role="tabpanel"]');
        if (panel?.hidden) select(tabs.find(tab => tab.getAttribute('aria-controls') === panel.id));
    }, true);
    let wasOpen = false;
    let returnFocus;
    new MutationObserver(() => {
        const open = modal.classList.contains('show');
        if (open === wasOpen) return;
        wasOpen = open;
        if (open) {
            returnFocus = document.activeElement;
            select(tabs[0]);
            tabs[0].focus();
        } else if (returnFocus?.isConnected) returnFocus.focus({ preventScroll: true });
    }).observe(modal, { attributes: true, attributeFilter: ['class'] });
    // Keep keyboard users inside either room dialog, while nested confirmations retain priority.
    document.addEventListener('keydown', event => {
        if (event.key !== 'Tab') return;
        const active = [...document.querySelectorAll('#addRoomModal.show, #editRoomModal.show')].pop();
        if (!active || document.querySelector('#confirmDeletePhotoModal.show')) return;
        const controls = [...active.querySelectorAll('button, input, select, textarea, [tabindex="0"]')]
            .filter(el => !el.disabled && el.tabIndex >= 0 && el.getClientRects().length);
        const first = controls[0], last = controls.at(-1);
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
        if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
    });
    document.querySelectorAll('#addDropzone, #editDropzone').forEach(zone => {
        zone.tabIndex = 0;
        zone.setAttribute('role', 'button');
        zone.setAttribute('aria-label', 'Choose room photos');
        zone.addEventListener('keydown', event => {
            if (event.key === ' ' || event.key === 'Enter') { event.preventDefault(); zone.click(); }
        });
    });
})();
