// Shared guest overlays and appearance controls; existing APIs keep their behavior.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-appearance-choice]').forEach(input => input.addEventListener('change', () => {
        if (input.checked) window.ReservaTheme?.set(input.value);
    }));
    window.ReservaTheme?.sync();
    const panel = document.getElementById('notifDropdown');
    const bell = document.getElementById('notifBtn');
    if (!panel || !bell || !document.querySelector('.guest-header')) return;
    // Place both layers outside the sticky header's stacking context.
    const backdrop = document.createElement('div');
    backdrop.className = 'guest-notification-backdrop'; backdrop.hidden = true;
    backdrop.setAttribute('aria-hidden', 'true');
    document.body.append(backdrop, panel);
    panel.classList.add('guest-notification-panel');
    panel.setAttribute('aria-modal', 'true');
    const position = () => {
        if (!panel.classList.contains('show')) return;
        if (matchMedia('(min-width: 641px)').matches) {
            const box = bell.getBoundingClientRect();
            panel.style.top = Math.min(box.bottom + 12, innerHeight - 160) + 'px';
            panel.style.right = Math.max(16, innerWidth - box.right) + 'px';
        } else { panel.style.removeProperty('top'); panel.style.removeProperty('right'); }
    };
    let open = false;
    const inertState = new Map();
    const sync = () => {
        const next = panel.classList.contains('show');
        backdrop.hidden = !next;
        document.body.classList.toggle('guest-notifications-open', next);
        bell.setAttribute('aria-expanded', String(next));
        if (next && !open) {
            const menu = document.querySelector('.guest-menu'); if (menu) menu.open = false;
            document.querySelectorAll('.guest-header, #guest-main, .guest-footer').forEach(element => {
                inertState.set(element, element.inert); element.inert = true;
            });
            position(); panel.focus({preventScroll: true});
        } else if (!next && open) {
            inertState.forEach((value, element) => element.inert = value); inertState.clear();
            bell.focus({preventScroll: true});
        }
        open = next;
    };
    window.addEventListener('reserva:close-notifications', () => { panel.classList.remove('show'); sync(); });
    backdrop.addEventListener('click', () => panel.classList.remove('show'));
    new MutationObserver(sync).observe(panel, {attributes: true, attributeFilter: ['class']});
    window.addEventListener('resize', position);
    window.visualViewport?.addEventListener('resize', position);
    sync();
});
