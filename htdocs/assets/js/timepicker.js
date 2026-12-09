/**
 * RESERVA Custom Wheel Time Picker Component
 */

(function () {
    let currentInputId = null;
    let currentDisplayId = null;

    let selectedHour = 2;   // 1 to 12
    let selectedMin = 0;    // 0 to 59
    let selectedAmpm = 'PM'; // 'AM' or 'PM'

    // Create Modal HTML Structure
    function initTimePickerDOM() {
        if (document.getElementById('reservaTimePickerModal')) return;

        const overlay = document.createElement('div');
        overlay.id = 'reservaTimePickerOverlay';
        overlay.className = 'rtp-overlay';
        overlay.onclick = window.closeTimePicker;

        const modal = document.createElement('div');
        modal.id = 'reservaTimePickerModal';
        modal.className = 'rtp-modal';
        modal.innerHTML = `
            <div class="rtp-header">Select time</div>
            <div class="rtp-picker-body">
                <div class="rtp-selection-box"></div>
                <div class="rtp-columns-wrap">
                    <div class="rtp-col" id="rtpHoursCol"></div>
                    <div class="rtp-colon">:</div>
                    <div class="rtp-col" id="rtpMinsCol"></div>
                    <div class="rtp-col" id="rtpAmpmCol">
                        <div class="rtp-item" data-val="AM">AM</div>
                        <div class="rtp-item" data-val="PM">PM</div>
                    </div>
                </div>
            </div>
            <div class="rtp-footer">
                <button type="button" class="rtp-btn rtp-btn-cancel" onclick="closeTimePicker()">Cancel</button>
                <button type="button" class="rtp-btn rtp-btn-save" onclick="saveTimePicker()">Save</button>
            </div>
        `;

        document.body.appendChild(overlay);
        document.body.appendChild(modal);

        buildWheelItems();
    }

    function buildWheelItems() {
        const hoursCol = document.getElementById('rtpHoursCol');
        const minsCol = document.getElementById('rtpMinsCol');

        // Hours 01..12
        hoursCol.innerHTML = '';
        for (let h = 1; h <= 12; h++) {
            const hStr = h < 10 ? '0' + h : '' + h;
            const div = document.createElement('div');
            div.className = 'rtp-item';
            div.setAttribute('data-val', h);
            div.textContent = hStr;
            div.onclick = () => scrollToItem(hoursCol, div);
            hoursCol.appendChild(div);
        }

        // Minutes 00..59 (steps of 5 or 1 for precise picking)
        minsCol.innerHTML = '';
        for (let m = 0; m < 60; m += 1) {
            const mStr = m < 10 ? '0' + m : '' + m;
            const div = document.createElement('div');
            div.className = 'rtp-item';
            div.setAttribute('data-val', m);
            div.textContent = mStr;
            div.onclick = () => scrollToItem(minsCol, div);
            minsCol.appendChild(div);
        }

        // Setup Scroll Event Listeners for wheel snapping
        [hoursCol, minsCol, document.getElementById('rtpAmpmCol')].forEach(col => {
            let scrollTimer = null;
            col.addEventListener('scroll', () => {
                clearTimeout(scrollTimer);
                scrollTimer = setTimeout(() => updateActiveItems(), 60);
            });
        });
    }

    function scrollToItem(container, item) {
        const itemTop = item.offsetTop;
        const containerHalf = container.clientHeight / 2;
        const itemHalf = item.clientHeight / 2;
        container.scrollTo({
            top: itemTop - containerHalf + itemHalf,
            behavior: 'smooth'
        });
    }

    function updateActiveItems() {
        const hoursCol = document.getElementById('rtpHoursCol');
        const minsCol = document.getElementById('rtpMinsCol');
        const ampmCol = document.getElementById('rtpAmpmCol');

        if (!hoursCol || !minsCol || !ampmCol) return;

        // Find item nearest to center for each column
        selectedHour = getCenterItemVal(hoursCol, 2);
        selectedMin = getCenterItemVal(minsCol, 0);

        // AM/PM calculation
        const ampmCenterItem = getCenterItem(ampmCol);
        if (ampmCenterItem) {
            selectedAmpm = ampmCenterItem.getAttribute('data-val') || 'PM';
            highlightColumnItems(ampmCol, ampmCenterItem);
        }

        const hItem = hoursCol.querySelector(`.rtp-item[data-val="${selectedHour}"]`);
        if (hItem) highlightColumnItems(hoursCol, hItem);

        const mItem = minsCol.querySelector(`.rtp-item[data-val="${selectedMin}"]`);
        if (mItem) highlightColumnItems(minsCol, mItem);
    }

    function getCenterItem(container) {
        const items = container.querySelectorAll('.rtp-item');
        const containerCenter = container.scrollTop + container.clientHeight / 2;
        let closest = null;
        let minDiff = Infinity;

        items.forEach(item => {
            const itemCenter = item.offsetTop + item.clientHeight / 2;
            const diff = Math.abs(containerCenter - itemCenter);
            if (diff < minDiff) {
                minDiff = diff;
                closest = item;
            }
        });
        return closest;
    }

    function getCenterItemVal(container, defaultVal) {
        const item = getCenterItem(container);
        return item ? parseInt(item.getAttribute('data-val'), 10) : defaultVal;
    }

    function highlightColumnItems(container, activeItem) {
        container.querySelectorAll('.rtp-item').forEach(el => {
            if (el === activeItem) {
                el.classList.add('selected');
            } else {
                el.classList.remove('selected');
            }
        });
    }

    // Open Picker Function
    window.openReservaTimePicker = function (inputId, displayId, initialValue) {
        initTimePickerDOM();

        currentInputId = inputId;
        currentDisplayId = displayId;

        // Parse initial 24h or 12h value (e.g. "14:00" or "02:00 PM")
        let val = initialValue || document.getElementById(inputId)?.value || '14:00';
        let h24 = 14, m = 0;

        if (val.includes(':')) {
            const parts = val.trim().split(':');
            h24 = parseInt(parts[0], 10) || 14;
            m = parseInt(parts[1], 10) || 0;
        }

        if (h24 >= 12) {
            selectedAmpm = 'PM';
            selectedHour = h24 === 12 ? 12 : h24 - 12;
        } else {
            selectedAmpm = 'AM';
            selectedHour = h24 === 0 ? 12 : h24;
        }
        selectedMin = m;

        // Show Modal & Overlay
        const overlay = document.getElementById('reservaTimePickerOverlay');
        const modal = document.getElementById('reservaTimePickerModal');

        overlay.classList.add('show');
        modal.classList.add('show');

        // Scroll wheels to selected values
        setTimeout(() => {
            const hoursCol = document.getElementById('rtpHoursCol');
            const minsCol = document.getElementById('rtpMinsCol');
            const ampmCol = document.getElementById('rtpAmpmCol');

            const hEl = hoursCol.querySelector(`.rtp-item[data-val="${selectedHour}"]`);
            if (hEl) scrollToItem(hoursCol, hEl);

            const mEl = minsCol.querySelector(`.rtp-item[data-val="${selectedMin}"]`);
            if (mEl) scrollToItem(minsCol, mEl);

            const aEl = ampmCol.querySelector(`.rtp-item[data-val="${selectedAmpm}"]`);
            if (aEl) scrollToItem(ampmCol, aEl);

            updateActiveItems();
        }, 50);
    };

    window.closeTimePicker = function () {
        const overlay = document.getElementById('reservaTimePickerOverlay');
        const modal = document.getElementById('reservaTimePickerModal');
        if (overlay && modal) {
            overlay.classList.remove('show');
            modal.classList.remove('show');
        }
    };

    window.saveTimePicker = function () {
        updateActiveItems();

        let h24 = selectedHour;
        if (selectedAmpm === 'PM' && selectedHour < 12) h24 += 12;
        if (selectedAmpm === 'AM' && selectedHour === 12) h24 = 0;

        const h24Str = (h24 < 10 ? '0' : '') + h24;
        const mStr = (selectedMin < 10 ? '0' : '') + selectedMin;
        const value24 = `${h24Str}:${mStr}`;

        const h12Str = (selectedHour < 10 ? '0' : '') + selectedHour;
        const displayFormatted = `${h12Str}:${mStr} ${selectedAmpm}`;

        if (currentInputId) {
            const inputEl = document.getElementById(currentInputId);
            if (inputEl) {
                inputEl.value = value24;
                inputEl.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }

        if (currentDisplayId) {
            const displayEl = document.getElementById(currentDisplayId);
            if (displayEl) {
                displayEl.textContent = displayFormatted;
            }
        }

        closeTimePicker();
    };

    document.addEventListener('DOMContentLoaded', initTimePickerDOM);
})();
