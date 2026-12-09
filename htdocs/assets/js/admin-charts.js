/* Shared Chart.js 4 presentation. PHP supplies real data and owns calculations. */
(() => {
    'use strict';
    const instances = new Set();
    const number = value => Number(value).toLocaleString('en-PH');
    const money = value => '₱' + Number(value).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const compactMoney = value => '₱' + Intl.NumberFormat('en-PH', { notation: 'compact', maximumFractionDigits: 1 }).format(Number(value));
    const palette = () => {
        const dark = document.documentElement.dataset.theme === 'dark';
        return {
            text: dark ? '#ececec' : '#252b36', muted: dark ? '#b4b4b4' : '#6c7687',
            surface: dark ? '#242424' : '#ffffff', grid: dark ? '#383838' : '#edf0f5',
            blue: dark ? '#85b1ff' : '#4b83e8', teal: dark ? '#68cdbb' : '#43aa98',
            rose: dark ? '#ec87aa' : '#d95684', gold: dark ? '#d9bc78' : '#967126',
            violet: dark ? '#b8a1e7' : '#9272c5', neutral: dark ? '#a8a8a8' : '#a5adba',
            soft: dark ? '#303030' : '#eef2f8'
        };
    };
    const alpha = (hex, opacity) => {
        const value = parseInt(hex.slice(1), 16);
        return `rgba(${value >> 16},${(value >> 8) & 255},${value & 255},${opacity})`;
    };
    const colorsFor = names => names.map(name => palette()[name] || palette().blue);
    const valueLabel = (value, format) => value === null || value === undefined ? 'No data'
        : format === 'currency' ? money(value) : format === 'percent' ? number(value) + '%' : number(value);
    const hasValue = values => values.some(value => value !== null && value !== undefined && Number.isFinite(Number(value)));

    function content(tag, className, text) {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    function prepare(canvas, config) {
        const wrapper = canvas.parentElement;
        wrapper.classList.add('rc-plot');
        const card = canvas.closest('.saas-card,.dash-card');
        card?.classList.add('reserva-chart-card');
        canvas.setAttribute('role', 'img');
        canvas.setAttribute('aria-label', config.title + (config.table === false ? '. Use left and right arrows to inspect values, or use the category buttons.' : '. Use left and right arrows to inspect values, or open View chart data.'));
        canvas.tabIndex = 0;
        const tooltip = content('div', 'rc-float-tooltip');
        tooltip.setAttribute('role', 'tooltip'); tooltip.hidden = true;
        wrapper.append(tooltip);
        const live = content('span', 'rc-screen-reader');
        live.setAttribute('role', 'status'); live.setAttribute('aria-live', 'polite');
        wrapper.after(live);
        if (config.table !== false) {
            const details = content('details', 'rc-data');
            details.append(content('summary', '', 'View chart data'));
            const scroll = content('div', 'rc-data-scroll');
            scroll.tabIndex = 0; scroll.setAttribute('role', 'region'); scroll.setAttribute('aria-label', config.title + ' data');
            const table = content('table');
            const caption = content('caption', 'rc-screen-reader', config.title);
            table.append(caption);
            const head = table.createTHead().insertRow();
            const columns = config.tableColumns || ['Period', config.unit || 'Value'];
            columns.forEach(label => { const th = content('th', '', label); th.scope = 'col'; head.append(th); });
            const body = table.createTBody();
            (config.tableRows || config.labels.map((label, i) => [label, valueLabel(config.values[i], config.format)])).forEach(row => {
                const tr = body.insertRow(); row.forEach(value => tr.append(content('td', '', String(value))));
            });
            scroll.append(table); details.append(scroll);
            (config.tableHost || wrapper).after(details);
        }
        const empty = content('div', 'rc-empty-state', config.emptyMessage || 'No records in this period.');
        empty.hidden = true; wrapper.append(empty);
        return { canvas, wrapper, card, tooltip, live, empty, config, selected: null, chart: null };
    }

    function externalTooltip(state, { chart, tooltip }) {
        const panel = state.tooltip;
        if (!tooltip.opacity || !tooltip.dataPoints?.length) { panel.hidden = true; return; }
        const index = tooltip.dataPoints[0].dataIndex;
        panel.replaceChildren();
        const title = state.config.tooltipTitle?.(index) ?? state.config.labels[index];
        panel.append(content('div', 'rc-tip-title', title));
        const body = content('div', 'rc-tip-body');
        const rows = state.config.tooltipRows?.(index) || [valueLabel(state.config.values[index], state.config.format)];
        rows.forEach((row, i) => body.append(content('div', i === 0 ? 'rc-tip-main' : 'rc-tip-detail', row)));
        panel.append(body); panel.hidden = false;
        const canvasBox = chart.canvas.getBoundingClientRect(), hostBox = state.wrapper.getBoundingClientRect();
        const point = tooltip.dataPoints.find(item => item.dataset.type !== 'line') || tooltip.dataPoints[0];
        const caretX = point.element.x, caretY = point.element.y;
        const originX = canvasBox.left - hostBox.left, originY = canvasBox.top - hostBox.top;
        let left = originX + caretX + 14;
        if (left + panel.offsetWidth > state.wrapper.clientWidth - 4) left = originX + caretX - panel.offsetWidth - 14;
        panel.style.left = Math.max(4, Math.min(left, state.wrapper.clientWidth - panel.offsetWidth - 4)) + 'px';
        panel.style.top = Math.max(4, Math.min(originY + caretY + 10, state.wrapper.clientHeight - panel.offsetHeight - 4)) + 'px';
    }

    const crosshair = {
        id: 'reservaCrosshair',
        afterDatasetsDraw(chart, _args, options) {
            if (!options.enabled) return;
            const active = chart.getActiveElements();
            if (!active.length || !chart.chartArea) return;
            const { x, y } = active[0].element;
            if (!Number.isFinite(x) || !Number.isFinite(y)) return;
            const { ctx, chartArea: area } = chart;
            const p = palette();
            ctx.save(); ctx.strokeStyle = alpha(p.blue, .38); ctx.lineWidth = 1; ctx.setLineDash([2, 4]);
            ctx.beginPath(); ctx.moveTo(x, area.top); ctx.lineTo(x, area.bottom);
            ctx.moveTo(area.left, y); ctx.lineTo(area.right, y); ctx.stroke(); ctx.setLineDash([]);
            ctx.fillStyle = alpha(p.blue, .12); ctx.beginPath(); ctx.arc(x, y, 8, 0, Math.PI * 2); ctx.fill();
            ctx.fillStyle = p.blue; ctx.strokeStyle = p.surface; ctx.lineWidth = 2;
            ctx.beginPath(); ctx.arc(x, y, 3.5, 0, Math.PI * 2); ctx.fill(); ctx.stroke(); ctx.restore();
        }
    };

    function baseOptions(state) {
        return {
            responsive: true, maintainAspectRatio: false, resizeDelay: 70,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: { enabled: false, external: context => externalTooltip(state, context) },
                reservaCrosshair: { enabled: false }
            },
            onResize(chart, size) {
                if (state.motionRunning && !state.motionUpdating) state.finishMotion?.();
                if (chart.config.type === 'doughnut') return;
                if (chart.options.scales.x?.ticks) chart.options.scales.x.ticks.maxTicksLimit = size.width < 450 ? 4 : 8;
            }
        };
    }

    function register(state, applyTheme) {
        state.applyTheme = applyTheme;
        instances.add(state);
        const chart = state.chart;
        // Keep the real dataset intact; only Chart.js element geometry is animated.
        const update = chart.update.bind(chart);
        state.finishMotion = () => {
            state.motionRecord && (state.motionRecord.played = true);
            if (!state.motionRunning) return;
            state.motionRunning = false;
            chart.stop(); chart.options.animation = false;
            state.motionUpdating = true;
            update('none');
            state.motionUpdating = false;
        };
        chart.update = (...args) => {
            state.finishMotion();
            return update(...args);
        };
        const exportImage = chart.toBase64Image.bind(chart);
        chart.toBase64Image = (...args) => { state.finishMotion(); return exportImage(...args); };
        ['pointermove', 'pointerdown', 'focus', 'keydown'].forEach(type => {
            state.canvas.addEventListener(type, () => state.finishMotion(), { capture: true });
        });
        state.canvas.addEventListener('keydown', event => {
            const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End', 'Escape'];
            if (!keys.includes(event.key)) return;
            event.preventDefault();
            if (event.key === 'Escape') {
                chart.setActiveElements([]); chart.tooltip.setActiveElements([], { x: 0, y: 0 }); chart.update('none'); return;
            }
            const valid = state.config.values.map((v, i) => v === null || v === undefined ? -1 : i).filter(i => i >= 0);
            if (!valid.length) return;
            const current = chart.getActiveElements()[0]?.index;
            let position = valid.indexOf(current);
            if (event.key === 'Home') position = 0;
            else if (event.key === 'End') position = valid.length - 1;
            else position = Math.max(0, Math.min(valid.length - 1, position + (event.key === 'ArrowRight' ? 1 : -1)));
            const index = valid[position];
            const point = chart.getDatasetMeta(0).data[index];
            chart.setActiveElements([{ datasetIndex: 0, index }]);
            chart.tooltip.setActiveElements([{ datasetIndex: 0, index }], { x: point.x, y: point.y });
            chart.update('none');
            state.live.textContent = [state.config.labels[index], ...(state.config.tooltipRows?.(index) || [valueLabel(state.config.values[index], state.config.format)])].join('. ');
        });
        state.canvas.addEventListener('blur', () => {
            chart.setActiveElements([]); chart.tooltip.setActiveElements([], { x: 0, y: 0 }); chart.update('none');
        });
        applyTheme(); chart.update('none');
        const opening = () => {
            const motion = window.ReservaAdminMotion;
            if (!motion || state.wrapper.classList.contains('rc-is-empty')) return;
            state.motionRecord = motion.watch(state.canvas, () => {
                state.motionRunning = true; state.motionBegan = performance.now();
                chart.options.animation = {
                    duration: context => 600 - (context.type === 'data' && chart.config.type === 'bar' && context.datasetIndex === 0
                        ? Math.min(context.dataIndex * 20, 90) : 0),
                    easing: 'easeOutCubic', animateRotate: true, animateScale: false,
                    delay: context => context.type === 'data' && chart.config.type === 'bar' && context.datasetIndex === 0
                        ? Math.min(context.dataIndex * 20, 90) : 0,
                    onComplete: () => state.finishMotion()
                };
                state.motionUpdating = true;
                chart.reset();
                // This bundled Chart.js reset leaves the bar's value-axis size undefined.
                // Seed its visual size explicitly, retaining the final parsed values.
                if (chart.config.type === 'bar') chart.getDatasetMeta(0).data.forEach(bar => {
                    if (state.config.horizontal) bar.width = 0;
                    else bar.height = 0;
                });
                // Reference lines are context rather than measured bars, so remain settled.
                update(context => context.datasetIndex > 0 ? 'none' : 'default');
                state.motionUpdating = false;
            }, () => state.finishMotion());
        };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', opening, { once: true });
        else opening();
        window.addEventListener('reserva:adminvisit', opening);
        return chart;
    }

    function axes(format, horizontal = false) {
        const value = {
            beginAtZero: true, border: { display: false }, grid: { color: palette().grid, drawTicks: false },
            ticks: { padding: 10, font: { family: 'Inter, sans-serif', size: 12 }, maxTicksLimit: 5,
                callback: n => format === 'currency' ? compactMoney(n) : format === 'percent' ? n + '%' : Number.isInteger(n) ? number(n) : '' }
        };
        const category = { border: { display: false }, grid: { display: false }, ticks: { padding: 10, maxRotation: 0, autoSkip: true, maxTicksLimit: 8, font: { family: 'Inter, sans-serif', size: 12 } } };
        return horizontal ? { x: value, y: category } : { x: category, y: value };
    }

    function area(id, config) {
        const canvas = document.getElementById(id); if (!canvas) return null;
        const state = prepare(canvas, config);
        const empty = !hasValue(config.values);
        state.empty.hidden = !empty; state.wrapper.classList.toggle('rc-is-empty', empty);
        const dataset = { label: config.title, data: config.values, fill: true, borderWidth: 1.4,
            cubicInterpolationMode: 'monotone', spanGaps: false,
            pointRadius: config.values.filter(v => v !== null && v !== undefined).length === 1 ? 3 : 0,
            pointHoverRadius: 4, pointHitRadius: 16, pointBorderWidth: 2 };
        const options = baseOptions(state); options.scales = axes(config.format);
        if (config.format === 'percent') options.scales.y.max = 100;
        options.plugins.reservaCrosshair.enabled = true;
        options.scales.x.display = options.scales.y.display = !empty;
        state.chart = new Chart(canvas, { type: 'line', data: { labels: config.labels, datasets: [dataset] }, options, plugins: [crosshair] });
        return register(state, () => {
            const p = palette(); dataset.borderColor = p.blue; dataset.pointBackgroundColor = p.blue; dataset.pointBorderColor = p.surface;
            dataset.backgroundColor = context => {
                const area = context.chart.chartArea; if (!area) return alpha(p.blue, .1);
                const gradient = context.chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
                gradient.addColorStop(0, alpha(p.blue, .26)); gradient.addColorStop(1, alpha(p.blue, .025)); return gradient;
            };
            themeAxes(state.chart);
        });
    }

    function bars(id, config) {
        const canvas = document.getElementById(id); if (!canvas) return null;
        const state = prepare(canvas, config), horizontal = !!config.horizontal;
        const empty = !config.values.some(v => Number(v) > 0);
        state.empty.hidden = !empty; state.wrapper.classList.toggle('rc-is-empty', empty);
        const dataset = { label: config.title, data: config.values, borderRadius: 5, borderSkipped: false,
            maxBarThickness: horizontal ? 20 : 38, categoryPercentage: .7, barPercentage: .72 };
        const datasets = [dataset];
        if (config.average !== undefined) datasets.push({ type: 'line', label: '6-month average', data: config.values.map(() => config.average), borderWidth: 1.5, borderDash: [4, 4], pointRadius: 0, fill: false });
        const options = baseOptions(state); options.indexAxis = horizontal ? 'y' : 'x'; options.scales = axes(config.format, horizontal);
        options.interaction.axis = horizontal ? 'y' : 'x';
        const valueAxis = horizontal ? 'x' : 'y';
        if (config.max !== undefined) options.scales[valueAxis].max = config.max;
        options.scales.x.display = options.scales.y.display = !empty;
        if (horizontal) {
            options.scales.x.suggestedMax = Math.max(...config.values.map(Number), 1) * 1.22;
            options.scales.y.ticks.callback = function (index) {
                const label = this.getLabelForValue(index); const max = this.chart.width < 450 ? 16 : 28;
                return label.length > max ? label.slice(0, max - 1) + '…' : label;
            };
        }
        const labels = { id: 'reservaBarValues', afterDatasetsDraw(chart) {
            if (!horizontal || empty || state.motionRunning) return;
            const { ctx, chartArea } = chart; ctx.save(); ctx.fillStyle = palette().text;
            ctx.font = '500 12px Inter, sans-serif'; ctx.textBaseline = 'middle';
            chart.getDatasetMeta(0).data.forEach((bar, i) => {
                const label = number(config.values[i]);
                ctx.fillText(label, Math.min(bar.x + 7, chartArea.right - ctx.measureText(label).width), bar.y);
            }); ctx.restore();
        } };
        state.chart = new Chart(canvas, { type: 'bar', data: { labels: config.labels, datasets }, options, plugins: [labels] });
        if (config.average !== undefined) {
            const legend = content('div', 'rc-average-key');
            legend.append(content('span', 'rc-average-line'), document.createTextNode('6-month average · ' + money(config.average)));
            state.wrapper.after(legend);
        }
        return register(state, () => {
            const p = palette();
            dataset.backgroundColor = config.colors ? colorsFor(config.colors) : horizontal ? p.blue
                : config.values.map((_v, i) => i === config.values.length - 1 ? p.blue : alpha(p.blue, .28));
            dataset.hoverBackgroundColor = p.blue;
            if (datasets[1]) datasets[1].borderColor = p.gold;
            themeAxes(state.chart);
        });
    }

    function doughnut(id, config) {
        const canvas = document.getElementById(id); if (!canvas) return null;
        const state = prepare(canvas, { ...config, table: false });
        const total = config.values.reduce((sum, value) => sum + Number(value), 0);
        state.wrapper.classList.add('rc-donut-plot');
        const layout = content('div', 'rc-donut-layout'); state.wrapper.before(layout); layout.append(state.wrapper);
        const legend = content('div', 'rc-donut-legend'); legend.setAttribute('role', 'group'); legend.setAttribute('aria-label', config.title + ' categories'); layout.append(legend);
        const colorNames = config.colors || ['blue', 'teal', 'rose', 'violet', 'gold', 'neutral'];
        function select(index) {
            state.finishMotion?.();
            state.selected = state.selected === index ? null : index;
            updateColors();
            [...legend.children].forEach((button, i) => button.setAttribute('aria-pressed', String(state.selected === i)));
            state.chart.update('none');
            state.live.textContent = state.selected === null ? `${total} total bookings` : `${config.labels[index]}: ${config.values[index]} bookings`;
        }
        config.labels.forEach((label, i) => {
            const count = Number(config.values[i]), percent = total ? count / total * 100 : 0;
            const button = content('button', 'rc-legend-row'); button.type = 'button'; button.setAttribute('aria-pressed', 'false');
            button.setAttribute('aria-label', `${label}: ${count} bookings, ${percent.toFixed(1)} percent. Select to highlight.`);
            const name = content('span', 'rc-legend-name'); const swatch = content('i', 'rc-legend-swatch'); swatch.dataset.color = colorNames[i % colorNames.length];
            name.append(swatch, content('span', '', label));
            button.append(name, content('span', 'rc-legend-percent', percent.toFixed(1).replace(/\.0$/, '') + '%'), content('span', 'rc-legend-count', number(count) + ' bookings'));
            button.addEventListener('click', () => select(i)); legend.append(button);
        });
        if (!total) {
            legend.replaceChildren(content('p', 'rc-donut-empty', config.emptyMessage || 'No bookings in this period.'));
            canvas.tabIndex = -1;
        }
        const center = { id: 'reservaDoughnutCenter', afterDraw(chart) {
            const { ctx, chartArea } = chart; if (!chartArea) return;
            const p = palette(), x = (chartArea.left + chartArea.right) / 2, y = (chartArea.top + chartArea.bottom) / 2;
            ctx.save();
            if (!total) { ctx.strokeStyle = p.soft; ctx.lineWidth = 28; ctx.beginPath(); ctx.arc(x, y, Math.max(20, Math.min(chartArea.width, chartArea.height) / 2 - 25), 0, Math.PI * 2); ctx.stroke(); }
            const index = state.selected;
            const elapsed = state.motionRunning ? Math.min(1, (performance.now() - state.motionBegan) / 500) : 1;
            const progress = 1 - Math.pow(1 - elapsed, 3);
            const text = number(index === null ? Math.round(total * progress) : config.values[index]);
            let fontSize = 25; ctx.font = `500 ${fontSize}px Inter, sans-serif`;
            while (ctx.measureText(text).width > 102 && fontSize > 13) ctx.font = `500 ${--fontSize}px Inter, sans-serif`;
            ctx.fillStyle = p.text; ctx.textAlign = 'center'; ctx.textBaseline = 'middle'; ctx.fillText(text, x, y - 6);
            const label = index === null ? 'Total bookings' : config.labels[index];
            ctx.font = '400 12px Inter, sans-serif'; ctx.fillStyle = p.muted;
            let short = label; while (ctx.measureText(short).width > 106 && short.length > 3) short = short.slice(0, -2) + '…';
            ctx.fillText(short, x, y + 18); ctx.restore();
        } };
        const options = baseOptions(state); options.cutout = '67%'; options.radius = '90%';
        options.interaction = { mode: 'nearest', intersect: true };
        options.onClick = (_event, active) => { if (active.length) select(active[0].index); };
        state.chart = new Chart(canvas, { type: 'doughnut', data: { labels: config.labels, datasets: [{ data: config.values, borderWidth: 0, borderRadius: 6, spacing: 3, hoverOffset: 3 }] }, options, plugins: [center] });
        function updateColors() {
            const colors = colorsFor(config.values.map((_v, i) => colorNames[i % colorNames.length]));
            state.chart.data.datasets[0].backgroundColor = colors.map((color, i) => state.selected === null || state.selected === i ? color : alpha(color, .22));
            state.chart.options.color = palette().muted;
        }
        return register(state, updateColors);
    }

    function themeAxes(chart) {
        const p = palette(); chart.options.color = p.muted;
        for (const scale of Object.values(chart.options.scales)) {
            if (scale.ticks) scale.ticks.color = p.muted;
            if (scale.grid) scale.grid.color = p.grid;
        }
    }
    let previousTheme = document.documentElement.dataset.theme;
    if (typeof MutationObserver === 'function') new MutationObserver(() => {
        if (previousTheme === document.documentElement.dataset.theme) return;
        previousTheme = document.documentElement.dataset.theme;
        for (const state of instances) {
            if (!state.canvas.isConnected) { state.chart.destroy(); instances.delete(state); continue; }
            state.finishMotion?.(); state.applyTheme(); state.chart.update('none');
        }
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    window.ReservaCharts = { area, bars, doughnut, money, number, instances };
})();
