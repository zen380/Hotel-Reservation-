document.addEventListener('DOMContentLoaded', () => {
    let dirty = false;
    document.querySelectorAll('[data-dirty-form]').forEach(form => {
        const markDirty = (e) => {
            if (e.target && e.target.name === 'theme_pref') return;
            dirty = true;
            const status = document.querySelector('[data-dirty-status]');
            if (status) status.textContent = 'Unsaved changes';
        };
        form.addEventListener('input', markDirty);
        form.addEventListener('change', markDirty);
        form.addEventListener('submit', () => { dirty = false; });
    });
    window.addEventListener('beforeunload', event => {
        if (dirty) { event.preventDefault(); event.returnValue = ''; }
    });
    const review = document.querySelector('[data-review]');
    if (review && typeof HTMLDialogElement !== 'undefined') {
        const dialog = document.createElement('dialog');
        dialog.className = 'admin-review-dialog';
        dialog.setAttribute('aria-labelledby', 'review-title');
        review.before(dialog);
        dialog.append(review);
        dialog.showModal();
    }
    document.querySelector('[data-copy-recovery]')?.addEventListener('click', async () => {
        const status = document.querySelector('[data-copy-status]');
        try {
            await navigator.clipboard.writeText(document.getElementById('recovery-code').textContent);
            status.textContent = 'Copied';
        } catch { status.textContent = 'Select the code to copy it manually.'; }
    });
});
