// Filters only the reviews already rendered by the existing landing-page query.
(() => {
    const section = document.getElementById('reviews');
    if (!section) return;
    const buttons = section.querySelectorAll('[data-review-filter]');
    const cards = section.querySelectorAll('[data-review-room]');
    const status = section.querySelector('.rr-list-note');
    const initialStatus = status?.textContent;
    buttons.forEach(button => button.addEventListener('click', () => {
        const filter = button.dataset.reviewFilter;
        buttons.forEach(control => control.setAttribute('aria-pressed', String(control === button)));
        let visible = 0;
        cards.forEach(card => {
            card.hidden = filter !== 'all' && card.dataset.reviewRoom !== filter;
            if (!card.hidden) visible++;
        });
        if (status) status.textContent = filter === 'all' ? initialStatus : `${visible} ${button.dataset.reviewLabel} review${visible === 1 ? '' : 's'}`;
    }));
})();
