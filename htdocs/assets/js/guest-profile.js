function initGuestProfile(initialSection = 'personal', failedSave = false) {
    const form = document.getElementById('profileForm');
    const cards = Array.from(form.querySelectorAll('[data-profile-section]'));
    const nav = form.querySelector('.ps-section-nav');
    form.querySelectorAll('.ps-toggle input').forEach(input => {
        const title = input.closest('.ps-security-option')?.querySelector('.ps-security-title')?.textContent;
        if (title) input.setAttribute('aria-label', title.trim());
    });
    const groups = {personal: ['personal', 'preferences'], appearance: ['appearance'], security: ['security', 'activity'], account: ['account']};
    const labels = {personal: 'Personal details', appearance: 'Appearance', security: 'Security', account: 'Account'};
    const buttons = new Map();
    const sectionFor = id => Object.keys(groups).find(key => groups[key].includes(id)) || 'personal';
    let selected = sectionFor(initialSection);
    form.classList.add('profile-enhanced');
    function showSection(id, focusHeading = false) {
        selected = sectionFor(id);
        cards.forEach(card => {
            const active = groups[selected].includes(card.dataset.profileSection);
            card.hidden = !active; card.classList.add('open');
            const heading = card.querySelector('.ps-card-title');
            heading.setAttribute('role', 'heading'); heading.setAttribute('aria-level', '2'); heading.tabIndex = -1;
        });
        buttons.forEach((button, key) => button.setAttribute('aria-current', String(key === selected)));
        if (focusHeading) {
            const heading = cards.find(card => !card.hidden)?.querySelector('.ps-card-title');
            heading?.focus({preventScroll: true});
            const box = heading?.getBoundingClientRect();
            if (box && (box.top < 90 || box.top > innerHeight - 100)) heading.scrollIntoView({block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
        }
    }
    cards.forEach(card => card.id = 'settings-' + card.dataset.profileSection);
    Object.keys(groups).forEach(id => {
        const button = document.createElement('button'); button.type = 'button'; button.textContent = labels[id];
        button.setAttribute('aria-controls', groups[id].filter(key => cards.some(card => card.dataset.profileSection === key)).map(key => 'settings-' + key).join(' '));
        button.addEventListener('click', () => showSection(id, true)); buttons.set(id, button); nav.append(button);
    });
    showSection(selected);
    form.addEventListener('invalid', event => {
        const card = event.target.closest('[data-profile-section]');
        if (card) showSection(card.dataset.profileSection);
    }, true);
    const password = form.elements.new_password;
    const current = form.elements.current_password;
    const passwordValidity = () => current.setCustomValidity(password.value && !current.value ? 'Enter your current password to change it.' : '');
    current.addEventListener('input', passwordValidity);
    password.addEventListener('input', passwordValidity);

    // Snapshot checked state too, including preferences that have been unchecked.
    const snapshot = () => JSON.stringify(Array.from(form.elements)
        .filter(el => el.name && !el.disabled && !el.hasAttribute('data-auto-preference') && !['file', 'submit', 'button'].includes(el.type))
        .map(el => [el.name, el.type === 'checkbox' || el.type === 'radio' ? el.checked : el.value]));
    const original = snapshot();
    const file = document.getElementById('avatarUpload');
    const save = document.getElementById('profileSaveChanges');
    const status = document.getElementById('profileChangeStatus');
    function checkChanges() {
        const changed = failedSave || snapshot() !== original || file.files.length > 0;
        document.getElementById('actionBar').classList.toggle('visible', changed);
        document.getElementById('actionBar').hidden = !changed;
        status.textContent = changed ? 'Unsaved Changes' : 'No unsaved changes';
        document.querySelector('.ps-action-text span').textContent = changed ? 'Please save your profile changes.' : 'Your profile is up to date.';
        save.disabled = !changed;
        if (changed) requestAnimationFrame(() => keepFieldVisible());
    }
    form.addEventListener('input', checkChanges);
    form.addEventListener('change', checkChanges);
    checkChanges();
    const keepFieldVisible = () => {
        const field = document.activeElement;
        const actionBar = document.getElementById('actionBar');
        const typing = form.contains(field) && field.matches('input:not([type=checkbox]):not([type=radio]):not([type=file]), textarea, select');
        const viewport = window.visualViewport;
        const keyboardGap = typing && viewport ? Math.max(0, innerHeight - viewport.height - viewport.offsetTop) : 0;
        if (keyboardGap > 120) actionBar.style.bottom = keyboardGap + 12 + 'px';
        else actionBar.style.removeProperty('bottom');
        if (!typing) return;
        const bar = actionBar.getBoundingClientRect();
        const rect = field.getBoundingClientRect();
        if (!document.getElementById('actionBar').hidden && rect.bottom > bar.top - 16) window.scrollBy({top: rect.bottom - bar.top + 16, behavior: 'instant'});
    };
    form.addEventListener('focusin', () => requestAnimationFrame(keepFieldVisible));
    window.visualViewport?.addEventListener('resize', keepFieldVisible);
    window.visualViewport?.addEventListener('scroll', keepFieldVisible);
    const avatar = form.querySelector('.ps-avatar');
    avatar.addEventListener('keydown', event => {
        if (event.target === avatar && ['Enter', ' '].includes(event.key)) { event.preventDefault(); file.click(); }
    });
    let previewUrl;
    const originalPhoto = avatar.querySelector('img')?.getAttribute('src');
    file.addEventListener('change', () => {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        const chosen = file.files[0];
        if (chosen && (!['image/jpeg', 'image/png', 'image/webp'].includes(chosen.type) || chosen.size > 5 * 1024 * 1024)) {
            file.value = '';
            showToast('Choose a JPG, PNG or WebP photo up to 5 MB.', 'Photo not selected', 'danger');
        }
        let img = avatar.querySelector('img');
        if (!img) { img = document.createElement('img'); img.alt = 'Profile photo preview'; avatar.prepend(img); }
        if (file.files[0]) {
            previewUrl = URL.createObjectURL(file.files[0]); img.src = previewUrl; img.hidden = false;
        } else if (originalPhoto) { img.src = originalPhoto; img.hidden = false; }
        else img.hidden = true;
        checkChanges();
    });
    window.ReservaTheme?.sync();
    document.getElementById('cancelProfileChanges').addEventListener('click', () => {
        if (failedSave) { location.href = 'profile'; return; }
        form.reset(); current.setCustomValidity('');
        if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
        const image = avatar.querySelector('img');
        if (image) { if (originalPhoto) { image.src = originalPhoto; image.hidden = false; } else image.hidden = true; }
        window.checkPwdStrength?.(''); window.ReservaTheme?.sync(); checkChanges();
    });
    form.addEventListener('submit', () => { save.disabled = true; save.textContent = 'Saving…'; });
    // Browsers can restore a form from back/forward cache after navigation.
    window.addEventListener('pageshow', () => { save.textContent = 'Save changes'; checkChanges(); });

    const deletion = document.getElementById('delete-account');
    const deletionForm = document.getElementById('deleteAccountForm');
    const openDeletion = document.getElementById('openDeleteAccount');
    let deletionBusy = false;
    const closeDeletion = () => {
        if (deletionBusy) return;
        deletion.close();
        deletionForm.reset();
        document.body.style.overflow = '';
        openDeletion.focus();
    };
    const showDeletion = () => {
        deletion.showModal();
        document.body.style.overflow = 'hidden';
    };
    openDeletion.addEventListener('click', showDeletion);
    document.getElementById('closeDeleteAccount').addEventListener('click', closeDeletion);
    document.getElementById('cancelDeleteAccount').addEventListener('click', closeDeletion);
    deletion.addEventListener('cancel', event => { event.preventDefault(); closeDeletion(); });
    deletion.addEventListener('keydown', event => {
        if (event.key !== 'Tab') return;
        const controls = Array.from(deletion.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea')).filter(el => !el.disabled && el.getClientRects().length);
        const first = controls[0], last = controls[controls.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
    deletionForm.addEventListener('submit', event => {
        if (deletionBusy) { event.preventDefault(); return; }
        deletionBusy = true;
        // Leave the initiating button enabled so its name reaches the server.
        deletionForm.setAttribute('aria-busy', 'true');
        document.getElementById('confirmDeleteAccount').textContent = 'Please wait…';
    });
    deletionForm.addEventListener('click', event => {
        if (deletionBusy && event.target.closest('button')) event.preventDefault();
    });
    window.addEventListener('pageshow', () => {
        deletionBusy = false;
        deletionForm.removeAttribute('aria-busy');
        document.getElementById('confirmDeleteAccount').textContent = 'Permanently Delete Account';
    });
    if (deletion.dataset.open === 'true') showDeletion();
}
