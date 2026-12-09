document.addEventListener('DOMContentLoaded', () => {
    const main = document.querySelector('.admin-content');
    if (main && !main.id) main.id = 'admin-main';
    const sidebar = document.getElementById('adminSidebar');
    const toggle = document.querySelector('.admin-menu-toggle');
    const mobile = matchMedia('(max-width: 1199px)');
    const close = () => {
        document.body.classList.remove('sidebar-open');
        toggle?.setAttribute('aria-expanded', 'false');
        toggle?.focus();
    };
    const sync = () => {
        const open = document.body.classList.contains('sidebar-open');
        toggle?.setAttribute('aria-expanded', String(open));
        if (sidebar) sidebar.inert = mobile.matches && !open;
        if (main) main.inert = mobile.matches && open;
        if (!mobile.matches && open) document.body.classList.remove('sidebar-open');
    };
    new MutationObserver(sync).observe(document.body, { attributes:true, attributeFilter:['class'] });
    mobile.addEventListener('change', sync);
    sync();
    toggle?.addEventListener('click', () => {
        sync();
        if (document.body.classList.contains('sidebar-open')) sidebar?.querySelector('a')?.focus();
    });
    document.querySelector('.admin-drawer-close')?.addEventListener('click', close);
    sidebar?.querySelectorAll('a').forEach(link => link.addEventListener('click', close));
    document.querySelector('.sidebar-backdrop')?.addEventListener('click', close);
    const filterToggle = document.querySelector('.filters-toggle');
    filterToggle?.addEventListener('click', () => {
        const open = filterToggle.getAttribute('aria-expanded') !== 'true';
        filterToggle.setAttribute('aria-expanded', String(open));
        document.getElementById('advancedFilters')?.classList.toggle('is-open', open);
    });
    document.querySelectorAll('.ops-table').forEach(table => {
        const headers = [...table.querySelectorAll('thead th')].map(el => el.textContent.trim());
        table.querySelectorAll('tbody tr').forEach(row => [...row.children].forEach((td, i) => td.dataset.label = headers[i] || ''));
    });
    document.querySelector('.sb-link.active')?.setAttribute('aria-current', 'page');
    document.querySelectorAll('.fab-btn').forEach(button => button.setAttribute('aria-label', button.textContent.trim() || 'Add item'));
    document.querySelectorAll('.admin-content .form-label').forEach((label, index) => {
        if (label.tagName !== 'LABEL' || label.htmlFor) return;
        const control = label.parentElement.querySelector('input:not([type=hidden]),select,textarea');
        if (control) { control.id ||= 'admin-field-' + index; label.htmlFor = control.id; }
    });
    document.querySelectorAll('.admin-content table').forEach(table => {
        if (table.closest('.admin-table-scroll') || table.parentElement.closest('table')) return;
        const wrapper = document.createElement('div');
        wrapper.className = 'admin-table-scroll';
        wrapper.tabIndex = 0;
        wrapper.setAttribute('role', 'region');
        wrapper.setAttribute('aria-label', 'Scrollable table');
        table.before(wrapper);
        wrapper.append(table);
    });
    document.addEventListener('keydown', event => {
        if (!mobile.matches || !document.body.classList.contains('sidebar-open')) return;
        if (event.key === 'Escape') { close(); toggle?.focus(); }
        if (event.key === 'Tab') {
            const items = [...sidebar.querySelectorAll('a,button')].filter(el => el.getClientRects().length);
            const first = items[0], last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
        }
    });
});
