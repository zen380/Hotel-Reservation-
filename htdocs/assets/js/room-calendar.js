(() => {
    let openCell;
    const close = () => {
        openCell?.classList.remove('show-popover');
        openCell?.setAttribute('aria-expanded', 'false');
        openCell = null;
    };
    const place = () => {
        const popover = openCell?.querySelector('.bk-popover');
        if (!popover) return;
        const anchor = openCell.getBoundingClientRect();
        const box = popover.getBoundingClientRect();
        const width = document.documentElement.clientWidth;
        const height = document.documentElement.clientHeight;
        const left = Math.max(8, Math.min(anchor.left + anchor.width / 2 - box.width / 2, width - box.width - 8));
        let top = anchor.bottom + 6;
        if (top + box.height > height - 8) top = anchor.top - box.height - 6;
        popover.style.left = `${left}px`;
        popover.style.top = `${Math.max(8, top)}px`;
    };
    // Replaces the legacy inline handler while retaining its public name.
    window.togglePopover = (cell, event) => {
        event?.stopPropagation();
        if (!cell.querySelector('.bk-popover')) return;
        const wasOpen = openCell === cell;
        close();
        if (wasOpen) return;
        openCell = cell;
        cell.classList.add('show-popover');
        cell.setAttribute('aria-expanded', 'true');
        place();
    };
    document.querySelectorAll('.cal-day-cell, .t14-status-box').forEach(cell => {
        if (!cell.querySelector('.bk-popover')) return;
        cell.tabIndex = 0;
        cell.setAttribute('role', 'button');
        cell.setAttribute('aria-expanded', 'false');
        const date = cell.dataset.date || cell.closest('.t14-col')?.querySelector('.t14-date-num')?.textContent;
        cell.setAttribute('aria-label', `${date}: ${cell.querySelector('.pop-title')?.textContent}. View reservation`);
        cell.addEventListener('keydown', event => {
            if (event.target !== cell) return;
            if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); window.togglePopover(cell, event); }
        });
    });
    // Native links support keyboard activation as well as the existing click action.
    document.querySelectorAll('.pop-link').forEach(link => {
        const id = link.getAttribute('onclick')?.match(/openReservationModal\((\d+)\)/)?.[1];
        if (id) { link.href = `reservations.php?search=${id}`; link.target = '_top'; link.removeAttribute('onclick'); }
    });
    document.addEventListener('click', event => { if (!event.target.closest('.show-popover')) close(); });
    document.addEventListener('keydown', event => { if (event.key === 'Escape') { const cell = openCell; close(); cell?.focus(); } });
    window.addEventListener('resize', place);
    document.addEventListener('scroll', place, true);
    // The frame grows with wrapped controls and legends rather than adding another scrollbar.
    const resize = () => {
        if (!window.frameElement) return;
        window.frameElement.style.height = `${Math.ceil(document.querySelector('.cal-container').getBoundingClientRect().height) + 2}px`;
    };
    new ResizeObserver(resize).observe(document.querySelector('.cal-container'));
    try {
        const parentRoot = window.parent.document.documentElement;
        const syncTheme = () => document.documentElement.dataset.theme = parentRoot.dataset.theme || 'light';
        syncTheme();
        new MutationObserver(syncTheme).observe(parentRoot, { attributes: true, attributeFilter: ['data-theme'] });
    } catch (_) { /* Standalone calendar retains its default theme. */ }
    resize();
})();
