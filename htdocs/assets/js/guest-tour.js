// Scroll first, then reveal the next tip. No vendor modifications or policy claims.
document.addEventListener('DOMContentLoaded', () => {
    if (!window.driver?.js?.driver) return;
    let tour = null, busy = false, generation = 0, frame = 0, returnFocus = null;
    let savedScrollBehavior = '';
    const reduced = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
    const restoreScroll = () => { document.documentElement.style.scrollBehavior = savedScrollBehavior; };
    const stopMotion = () => { generation++; cancelAnimationFrame(frame); restoreScroll(); document.body.classList.remove('guest-tour-traveling'); busy = false; };
    function targetScroll(element) {
        const rect = element.getBoundingClientRect();
        const header = document.querySelector('.guest-header')?.getBoundingClientRect().height || 72;
        const topSpace = header + 28;
        const available = Math.max(100, innerHeight - topSpace - 280);
        return Math.max(0, Math.min(scrollY + rect.top - topSpace - Math.max(0, (available - rect.height) / 2), document.documentElement.scrollHeight - innerHeight));
    }
    function scrollToTarget(element, token) {
        const start = scrollY, end = targetScroll(element), distance = end - start;
        savedScrollBehavior = document.documentElement.style.scrollBehavior;
        document.documentElement.style.scrollBehavior = 'auto';
        if (reduced() || Math.abs(distance) < 3) { scrollTo(0, end); restoreScroll(); return Promise.resolve(token === generation); }
        const duration = Math.min(1000, 560 + Math.abs(distance) * .14);
        const began = performance.now();
        let lastProgress = 0;
        return new Promise(resolve => {
            const tick = now => {
                if (token !== generation) { resolve(false); return; }
                // A busy mobile render must not skip straight to the final position.
                const progress = Math.min(1, (now - began) / duration, lastProgress + .08);
                lastProgress = progress;
                const ease = progress < .5 ? 4 * progress ** 3 : 1 - (-2 * progress + 2) ** 3 / 2;
                scrollTo(0, start + distance * ease);
                if (progress < 1) frame = requestAnimationFrame(tick);
                else { restoreScroll(); resolve(true); }
            };
            frame = requestAnimationFrame(tick);
        });
    }
    function buildSteps() {
        const room = document.querySelector('.room-card-wrap');
        const steps = [
            {element: '#guest-hero-title', popover: {title: 'Welcome to RESERVA', description: 'A quick guide to finding a room and managing your stay.', side: 'bottom', align: 'center'}},
            {element: '.search-bar', popover: {title: 'Check dates and availability', description: 'Choose your dates, room type, and number of guests to find available rooms.', side: 'bottom', align: 'center'}}
        ];
        if (room) {
            steps.push({element: room.querySelector('.card-img') || room, popover: {title: 'Explore room photos', description: 'Select a room photo to open its gallery.', side: 'top', align: 'start'}});
            steps.push({element: room.querySelector('.room-desc-wrapper') || room.querySelector('.card-desc') || room, popover: {title: 'See what is included', description: 'Open the room details to read the description, amenities, and available guest feedback.', side: 'top', align: 'start'}});
            steps.push({element: room.querySelector('.card-price-row') || room.querySelector('.btn-book') || room, popover: {title: 'Continue to booking', description: 'Choose your room, then review the dates, price, and payment details before confirming.', side: 'top', align: 'end'}});
        } else steps.push({element: '#rooms', popover: {title: 'Explore available rooms', description: 'Browse the rooms matching your search. Adjust your dates or filters to see other options.', side: 'top', align: 'center'}});
        steps.push({element: '.guest-header', popover: {title: 'Manage your stay', description: 'Use your account menu to find bookings, guest requests, and appearance settings.', side: 'bottom', align: 'end'}});
        return steps.filter(step => typeof step.element !== 'string' || document.querySelector(step.element));
    }
    async function go(index, first = false) {
        if (busy || !tour) return;
        const steps = tour.getConfig().steps;
        if (index >= steps.length) { tour.destroy(); return; }
        if (index < 0) return;
        const element = typeof steps[index].element === 'string' ? document.querySelector(steps[index].element) : steps[index].element;
        if (!element) return;
        busy = true; const token = ++generation;
        document.body.classList.add('guest-tour-traveling');
        if (!await scrollToTarget(element, token) || !tour || token !== generation) return;
        // Prevent Driver's own scroll/focus from restarting the movement.
        document.activeElement?.blur();
        document.body.classList.remove('guest-tour-traveling');
        if (first) tour.drive(index); else tour.moveTo(index);
        tour.refresh(); busy = false;
    }
    function launch(trigger) {
        if (tour?.isActive() || busy) return;
        returnFocus = trigger;
        const menu = document.querySelector('.guest-menu'); if (menu) menu.open = false;
        document.getElementById('notifDropdown')?.classList.remove('show');
        document.getElementById('guestPopover')?.classList.remove('show');
        window.dispatchEvent(new Event('reserva:close-notifications'));
        tour = window.driver.js.driver({
            showProgress: true, progressText: 'Step {{current}} of {{total}}',
            animate: !reduced(), smoothScroll: false,
            overlayColor: '#171020', overlayOpacity: .58,
            popoverClass: 'reserva-tour-theme', stagePadding: 8, stageRadius: 16,
            nextBtnText: 'Next', prevBtnText: 'Back', doneBtnText: 'Done',
            onNextClick: () => go(tour.getActiveIndex() + 1),
            onPrevClick: () => go(tour.getActiveIndex() - 1),
            onPopoverRender: popover => {
                popover.closeButton.setAttribute('aria-label', 'Close tour');
                const skip = document.createElement('button'); skip.type = 'button';
                skip.className = 'guest-tour-skip'; skip.textContent = 'Skip tour';
                skip.addEventListener('click', () => tour?.destroy());
                popover.footer.prepend(skip);
            },
            onDestroyed: () => {
                stopMotion(); tour = null;
                try { localStorage.setItem('reserva_tour_completed', 'true'); } catch { /* Optional history. */ }
                const target = returnFocus?.getClientRects().length ? returnFocus : document.querySelector('.guest-menu > summary') || document.getElementById('startTourBtn');
                target?.focus({preventScroll: true});
            },
            steps: buildSteps()
        });
        go(0, true);
    }
    document.querySelectorAll('[data-start-tour]').forEach(trigger => trigger.addEventListener('click', event => { event.preventDefault(); launch(trigger); }));
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !busy) return;
        if (tour?.isActive()) tour.destroy(); else { stopMotion(); tour = null; returnFocus?.focus({preventScroll: true}); }
    });
    const url = new URL(location.href);
    if (url.searchParams.get('tour') === '1') {
        url.searchParams.delete('tour'); history.replaceState(null, '', url);
        launch(document.getElementById('startTourBtn'));
    }
});
