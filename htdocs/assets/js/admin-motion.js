/* Opening motion only: all final values remain server-owned. */
(() => {
    'use strict';
    if (window.ReservaAdminMotion) return;
    const preference = window.matchMedia?.('(prefers-reduced-motion: reduce)');
    const supported = typeof IntersectionObserver === 'function' && typeof requestAnimationFrame === 'function'
        && typeof MutationObserver === 'function' && typeof Intl?.NumberFormat === 'function' && !!preference;
    const records = new Set();
    let seen = new WeakSet();
    let filterNavigation = false;
    try {
        const previous = new URL(document.referrer), current = new URL(location.href);
        const navigation = performance.getEntriesByType('navigation')[0];
        const filters = ['period', 'from', 'to', 'start_date', 'end_date', 'status', 'search', 'filter', 'quick_filter', 'page'];
        filterNavigation = navigation?.type === 'navigate' && previous.origin === current.origin
            && previous.pathname === current.pathname && filters.some(key => previous.searchParams.get(key) !== current.searchParams.get(key));
    } catch (_) { /* A direct visit has no referrer. */ }
    const reduced = () => !supported || !!preference?.matches || filterNavigation;
    const observer = supported ? new IntersectionObserver(entries => {
        entries.forEach(entry => {
            if (!entry.isIntersecting) return;
            records.forEach(record => {
                if (record.element === entry.target && !record.played) {
                    record.played = true;
                    record.start();
                }
            });
            observer.unobserve(entry.target);
        });
    }, { threshold: 0 }) : null;

    function watch(element, start, finish) {
        const record = { element, start, played: false, finish() {
            record.played = true;
            finish();
        } };
        records.add(record);
        if (reduced() || document.hidden) record.finish();
        else observer.observe(element);
        return record;
    }
    function finishAll() {
        records.forEach(record => record.finish());
        observer?.disconnect();
    }
    function tween(duration, render, complete) {
        let frame, stopped = false;
        const began = performance.now();
        function tick(now) {
            if (stopped) return;
            const progress = Math.max(0, Math.min(1, (now - began) / duration));
            render(1 - Math.pow(1 - progress, 3));
            if (progress < 1) frame = requestAnimationFrame(tick);
            else { stopped = true; complete(); }
        }
        frame = requestAnimationFrame(tick);
        return () => { stopped = true; cancelAnimationFrame(frame); };
    }

    function counter(element) {
        if (element.dataset.adminMotionLive === 'true') return;
        const target = Number(element.dataset.adminCount);
        if (!Number.isFinite(target) || element.closest('table,input,textarea,select,[contenteditable="true"]')) return;
        // Formatting comes from explicit metadata; the original nodes are restored exactly.
        const original = [...element.childNodes];
        const finalText = element.textContent;
        const digits = Number(element.dataset.adminDecimals || 0);
        const prefix = element.dataset.adminPrefix || '';
        const suffix = element.dataset.adminSuffix || '';
        const formatter = new Intl.NumberFormat('en-PH', {
            useGrouping: element.dataset.adminGrouping === 'true',
            minimumFractionDigits: digits, maximumFractionDigits: digits
        });
        let stop, mutation, active = false, record;
        const clean = restore => {
            stop?.(); mutation?.disconnect();
            if (active && restore) element.replaceChildren(...original);
            active = false;
            element.classList.remove('admin-count-running');
        };
        record = watch(element, () => {
            if (target === 0 || reduced() || !element.isConnected) return;
            if (element.textContent !== finalText || Number(element.dataset.adminCount) !== target) {
                element.dataset.adminMotionLive = 'true'; return;
            }
            const width = element.getBoundingClientRect().width;
            const visual = document.createElement('span');
            visual.setAttribute('aria-hidden', 'true');
            visual.className = 'admin-count-visual';
            // Inline elements reserve the final width without widening full-width KPI blocks.
            const range = document.createRange(); range.selectNodeContents(element);
            visual.style.minWidth = Math.min(width, range.getBoundingClientRect().width) + 'px';
            const accessible = document.createElement('span');
            accessible.className = 'admin-motion-sr'; accessible.textContent = finalText;
            element.replaceChildren(visual, accessible);
            element.classList.add('admin-count-running'); active = true;
            const render = progress => {
                let value = target * progress;
                if (Math.abs(value) < .5 * Math.pow(10, -digits)) value = 0;
                visual.textContent = prefix + formatter.format(value) + suffix;
                mutation?.takeRecords();
            };
            render(0);
            mutation = new MutationObserver(() => {
                // A polling response owns the newest display. Never restore stale nodes over it.
                clean(false); record.played = true;
                if (Number(element.dataset.adminCount) !== target) {
                    const latest = Number(element.dataset.adminCount);
                    if (Number.isFinite(latest)) element.textContent = prefix + formatter.format(latest) + suffix;
                } else if (element.contains(visual)) {
                    element.textContent = visual.textContent; element.dataset.adminMotionLive = 'true';
                } else {
                    element.dataset.adminMotionLive = 'true';
                }
            });
            mutation.observe(element, { childList: true, subtree: true, characterData: true,
                attributes: true, attributeFilter: ['data-admin-count'] });
            stop = tween(500, render, () => clean(true));
        }, () => clean(true));
    }

    function entrance(element, index) {
        if (typeof element.animate !== 'function') return;
        let animation;
        const record = watch(element, () => {
            animation = element.animate([
                { opacity: .65, transform: 'translateY(6px)' },
                { opacity: 1, transform: 'translateY(0)' }
            ], { duration: 180, delay: Math.min(index * 30, 90), easing: 'cubic-bezier(.2,0,0,1)', fill: 'backwards' });
        }, () => { animation?.cancel(); });
        ['focusin', 'pointerdown'].forEach(type => element.addEventListener(type, () => record.finish(), { capture: true }));
    }

    function progress(element) {
        const finalWidth = element.style.width;
        const target = Number(element.dataset.adminProgress);
        if (!Number.isFinite(target)) return;
        let stop, mutation, active = false;
        watch(element, () => {
            const transition = element.style.transition;
            element.style.transition = 'none';
            element.style.width = '0%';
            active = true;
            element._adminFinishProgress = () => {
                if (!active) return;
                stop?.(); mutation?.disconnect(); active = false;
                element.style.width = finalWidth; element.style.transition = transition;
            };
            mutation = new MutationObserver(() => {
                stop?.(); mutation.disconnect(); active = false;
                if (Number(element.dataset.adminProgress) !== target) element.style.width = element.dataset.adminProgress + '%';
                element.style.transition = transition;
            });
            mutation.observe(element, { attributes: true, attributeFilter: ['style', 'data-admin-progress'] });
            stop = tween(500, value => {
                element.style.width = target * value + '%'; mutation.takeRecords();
            }, element._adminFinishProgress);
        }, () => element._adminFinishProgress?.());
    }
    function scan() {
        if (!document.body.classList.contains('admin-refresh')) return;
        const groups = new Map();
        document.querySelectorAll('[data-admin-enter]').forEach(element => {
            if (seen.has(element) || element.parentElement.closest('[data-admin-enter]')) return;
            seen.add(element);
            const index = groups.get(element.parentElement) || 0;
            groups.set(element.parentElement, index + 1); entrance(element, index);
        });
        document.querySelectorAll('[data-admin-count],[data-admin-progress]').forEach(element => {
            if (seen.has(element)) return;
            seen.add(element);
            if (element.hasAttribute('data-admin-count')) counter(element);
            else progress(element);
        });
    }
    window.ReservaAdminMotion = { watch, finishAll, reduced, scan };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan, { once: true });
    else scan();
    const preferenceChanged = () => { if (reduced()) finishAll(); };
    if (preference?.addEventListener) preference.addEventListener('change', preferenceChanged);
    else preference?.addListener?.(preferenceChanged);
    window.addEventListener('beforeprint', finishAll);
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        filterNavigation = false;
        finishAll(); records.clear(); seen = new WeakSet(); scan();
        window.dispatchEvent(new Event('reserva:adminvisit'));
    });
    document.addEventListener('visibilitychange', () => { if (document.hidden) finishAll(); });
    document.addEventListener('click', event => {
        if (event.target.closest('[data-admin-export],a[download],button[onclick*="export"],button[onclick*="print"]')) finishAll();
    }, true);
})();
