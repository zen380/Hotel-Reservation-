(() => {
    const dialog = document.getElementById('roomDetailsModal');
    const dataNode = document.getElementById('roomDetailsData');
    if (!dialog || !dataNode) return;
    let rooms;
    try { rooms = JSON.parse(dataNode.textContent); } catch { return; }
    const byId = id => document.getElementById(id);
    const iconLibrary = new Map([...document.querySelectorAll('#rdIconLibrary [data-room-icon]')].map(node => [node.dataset.roomIcon, node.querySelector('svg')]));
    let activeRoom = null, photoIndex = 0, restoreFocus = null, savedBody = null;

    function renderFeatures(host, features) {
        host.replaceChildren();
        features.forEach(feature => {
            const item = document.createElement('li');
            const icon = iconLibrary.get(feature.icon) || iconLibrary.get('feature');
            if (icon) item.append(icon.cloneNode(true));
            const text = document.createElement('span');
            text.textContent = feature.label;
            item.append(text); host.append(item);
        });
    }

    function showPhoto() {
        const photos = activeRoom?.photos || [];
        const image = byId('modalDetailImg');
        const placeholder = byId('rdPhotoPlaceholder');
        byId('rdPhotoControls').hidden = photos.length < 2;
        if (!photos.length) { image.hidden = true; image.removeAttribute('src'); placeholder.hidden = false; return; }
        image.hidden = false; placeholder.hidden = true;
        image.alt = `${activeRoom.room_type} room ${activeRoom.room_number}, photo ${photoIndex + 1} of ${photos.length}`;
        image.src = photos[photoIndex];
        byId('rdPhotoCount').textContent = `${photoIndex + 1} / ${photos.length}`;
    }

    function syncFavorite() {
        if (!activeRoom) return;
        const trigger = [...document.querySelectorAll('#rooms [data-room-favorite]')].find(node => node.dataset.roomFavorite === String(activeRoom.id));
        const selected = !!trigger?.checked;
        const button = byId('rdFavorite');
        button.dataset.roomFavorite = String(activeRoom.id);
        button.checked = selected;
        button.setAttribute('aria-label', `Favorite ${activeRoom.room_type} room ${activeRoom.room_number}`);
    }

    window.toggleRoomFavorite = (roomId, value) => {
        const buttons = [...document.querySelectorAll('[data-room-favorite]')].filter(node => node.dataset.roomFavorite === String(roomId));
        const selected = typeof value === 'boolean' ? value : !buttons[0]?.checked;
        buttons.forEach(button => { button.checked = selected; });
    };

    window.openRoomDetailsModal = roomId => {
        const room = rooms[roomId];
        if (!room) return;
        activeRoom = room; photoIndex = 0;
        byId('modalDetailName').textContent = `${room.room_type} Room`;
        byId('modalDetailNumber').textContent = `Room ${room.room_number}`;
        byId('modalDetailRating').textContent = room.review_count > 0 ? `${room.avg_rating} · ${room.review_count} ${room.review_count === 1 ? 'review' : 'reviews'}` : 'Not yet reviewed';
        byId('modalDetailDesc').textContent = room.description.trim() || 'Ask the hotel for more information about this room.';
        byId('modalDetailPrice').textContent = room.price;
        byId('modalDetailBookBtn').href = `user/book.php?room_id=${encodeURIComponent(room.id)}`;
        byId('modalDetailBookBtn').setAttribute('aria-label', `Book ${room.room_type} room ${room.room_number}`);
        const capacityFeatures = room.features.filter(feature => feature.icon === 'guests');
        renderFeatures(byId('modalDetailFeatures'), capacityFeatures);
        byId('modalDetailFeatures').hidden = capacityFeatures.length === 0;
        renderFeatures(byId('modalDetailAmenities'), room.amenities);
        byId('modalDetailAmenities').hidden = room.amenities.length === 0;
        byId('rdAmenitiesEmpty').hidden = room.amenities.length > 0;
        syncFavorite(); showPhoto();
        if (!dialog.open) {
            restoreFocus = document.activeElement;
            const gap = Math.max(0, window.innerWidth - document.documentElement.clientWidth);
            savedBody = {overflow: document.body.style.overflow, paddingRight: document.body.style.paddingRight};
            document.body.style.paddingRight = `${parseFloat(getComputedStyle(document.body).paddingRight || '0') + gap}px`;
            document.body.style.overflow = 'hidden';
            dialog.showModal();
        }
        dialog.querySelector('.rd-layout').scrollTop = 0;
        dialog.querySelector('.rd-info').scrollTop = 0;
        requestAnimationFrame(fitDialog);
    };
    function fitDialog() {
        if (!dialog.open) return;
        const info = dialog.querySelector('.rd-info'), content = dialog.querySelector('.rd-content');
        if (!content) return;
        const style = getComputedStyle(info);
        const padding = parseFloat(style.paddingTop) + parseFloat(style.paddingBottom);
        const footer = dialog.querySelector('.rd-footer').getBoundingClientRect().height;
        const stacked = matchMedia('(max-width:959px)').matches;
        const photo = stacked ? dialog.querySelector('.rd-photo').getBoundingClientRect().height - 28 : 0;
        const availableHeight = Math.min(window.innerHeight, window.visualViewport?.height || window.innerHeight);
        const maxHeight = availableHeight - (window.innerWidth <= 540 ? 16 : stacked ? 40 : 48);
        const height = Math.min(maxHeight, Math.max(stacked ? 360 : 420, content.getBoundingClientRect().height + padding + footer + photo + 2));
        dialog.style.height = height + 'px';
        dialog.style.top = Math.max(8, (availableHeight - height) / 2) + (window.visualViewport?.offsetTop || 0) + 'px';
        dialog.style.bottom = 'auto'; dialog.style.margin = '0 auto';
    }
    window.addEventListener('resize', () => requestAnimationFrame(fitDialog));
    window.visualViewport?.addEventListener('resize', () => requestAnimationFrame(fitDialog));
    window.visualViewport?.addEventListener('scroll', () => requestAnimationFrame(fitDialog));
    if (typeof ResizeObserver === 'function') {
        const observer = new ResizeObserver(() => requestAnimationFrame(fitDialog));
        observer.observe(dialog.querySelector('.rd-content'));
        observer.observe(dialog.querySelector('.rd-footer'));
    }
    window.closeRoomDetailsModal = () => { if (dialog.open) dialog.close(); };
    byId('rdClose').addEventListener('click', window.closeRoomDetailsModal);
    byId('rdFavorite').addEventListener('change', () => { if (activeRoom) window.toggleRoomFavorite(activeRoom.id, byId('rdFavorite').checked); });
    byId('rdPhotoPrev').addEventListener('click', () => { if (activeRoom?.photos.length) { photoIndex = (photoIndex - 1 + activeRoom.photos.length) % activeRoom.photos.length; showPhoto(); } });
    byId('rdPhotoNext').addEventListener('click', () => { if (activeRoom?.photos.length) { photoIndex = (photoIndex + 1) % activeRoom.photos.length; showPhoto(); } });
    byId('modalDetailImg').addEventListener('load', () => { byId('modalDetailImg').hidden = false; byId('rdPhotoPlaceholder').hidden = true; });
    byId('modalDetailImg').addEventListener('error', () => { byId('modalDetailImg').hidden = true; byId('rdPhotoPlaceholder').hidden = false; });
    dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;
        const bounds = dialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
    });
    dialog.addEventListener('close', () => {
        if (savedBody) { document.body.style.overflow = savedBody.overflow; document.body.style.paddingRight = savedBody.paddingRight; savedBody = null; }
        if (restoreFocus?.isConnected) restoreFocus.focus({preventScroll:true});
    });
})();
