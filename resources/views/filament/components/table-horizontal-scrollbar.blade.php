<script>
(() => {
    if (window.__clubTableHScrollInitialized) {
        return;
    }
    window.__clubTableHScrollInitialized = true;

    const STEP_PX = 240;

    function enhanceTableContainer(container) {
        if (!container || container.dataset.clubHScrollReady === '1') {
            return;
        }
        container.dataset.clubHScrollReady = '1';

        if (!container.hasAttribute('tabindex')) {
            container.setAttribute('tabindex', '0');
        }

        const bar = document.createElement('div');
        bar.className = 'club-table-hscroll-bar no-print';
        bar.hidden = true;
        bar.setAttribute('aria-label', 'Horizontal table scroll controls');

        const leftBtn = document.createElement('button');
        leftBtn.type = 'button';
        leftBtn.className = 'club-table-hscroll-btn';
        leftBtn.textContent = '◀';
        leftBtn.title = 'Scroll columns left';
        leftBtn.setAttribute('aria-label', 'Scroll table columns left');

        const track = document.createElement('div');
        track.className = 'club-table-hscroll-track';
        track.setAttribute('role', 'scrollbar');
        track.setAttribute('aria-orientation', 'horizontal');
        track.setAttribute('aria-valuemin', '0');
        track.setAttribute('aria-valuemax', '100');
        track.setAttribute('aria-valuenow', '0');
        track.setAttribute('aria-label', 'Table horizontal scroll bar');

        const thumb = document.createElement('div');
        thumb.className = 'club-table-hscroll-thumb';
        track.appendChild(thumb);

        const rightBtn = document.createElement('button');
        rightBtn.type = 'button';
        rightBtn.className = 'club-table-hscroll-btn';
        rightBtn.textContent = '▶';
        rightBtn.title = 'Scroll columns right';
        rightBtn.setAttribute('aria-label', 'Scroll table columns right');

        const hint = document.createElement('span');
        hint.className = 'club-table-hscroll-hint hidden sm:inline';
        hint.textContent = 'Scroll columns (or Shift + Wheel)';

        bar.append(leftBtn, track, rightBtn, hint);
        container.parentNode?.insertBefore(bar, container);

        function sync() {
            const scrollWidth = container.scrollWidth;
            const clientWidth = container.clientWidth;
            const maxScroll = Math.max(0, scrollWidth - clientWidth);

            if (maxScroll <= 2) {
                bar.hidden = true;
                return;
            }

            bar.hidden = false;
            const trackWidth = track.clientWidth || 1;
            const thumbWidth = Math.max(36, Math.round((clientWidth / scrollWidth) * trackWidth));
            const maxThumbLeft = Math.max(0, trackWidth - thumbWidth);
            const ratio = maxScroll > 0 ? Math.min(1, Math.max(0, container.scrollLeft / maxScroll)) : 0;
            const thumbLeft = Math.round(ratio * maxThumbLeft);

            thumb.style.width = `${thumbWidth}px`;
            thumb.style.transform = `translateX(${thumbLeft}px)`;
            track.setAttribute('aria-valuenow', String(Math.round(ratio * 100)));

            leftBtn.disabled = container.scrollLeft <= 1;
            rightBtn.disabled = container.scrollLeft >= maxScroll - 1;
        }

        leftBtn.addEventListener('click', () => {
            container.scrollBy({ left: -STEP_PX, behavior: 'smooth' });
        });

        rightBtn.addEventListener('click', () => {
            container.scrollBy({ left: STEP_PX, behavior: 'smooth' });
        });

        // Shift + Mouse Wheel scrolls horizontally when hovering the table
        container.addEventListener('wheel', (event) => {
            if (!event.shiftKey) return;
            const maxScroll = container.scrollWidth - container.clientWidth;
            if (maxScroll <= 2) return;
            const delta = Math.abs(event.deltaY) >= Math.abs(event.deltaX) ? event.deltaY : event.deltaX;
            if (delta !== 0) {
                event.preventDefault();
                container.scrollLeft += delta;
            }
        }, { passive: false });

        // Dragging the thumb with a mouse
        let dragState = null;
        thumb.addEventListener('pointerdown', (event) => {
            event.preventDefault();
            event.stopPropagation();
            thumb.classList.add('is-dragging');
            thumb.setPointerCapture?.(event.pointerId);
            dragState = {
                startX: event.clientX,
                startScrollLeft: container.scrollLeft,
            };
        });

        thumb.addEventListener('pointermove', (event) => {
            if (!dragState) return;
            const maxScroll = Math.max(0, container.scrollWidth - container.clientWidth);
            const trackWidth = track.clientWidth || 1;
            const thumbWidth = thumb.offsetWidth || 36;
            const maxThumbTravel = Math.max(1, trackWidth - thumbWidth);
            const dx = event.clientX - dragState.startX;
            container.scrollLeft = dragState.startScrollLeft + (dx / maxThumbTravel) * maxScroll;
        });

        const endDrag = (event) => {
            if (!dragState) return;
            dragState = null;
            thumb.classList.remove('is-dragging');
            if (event?.pointerId !== undefined) {
                thumb.releasePointerCapture?.(event.pointerId);
            }
        };
        thumb.addEventListener('pointerup', endDrag);
        thumb.addEventListener('pointercancel', endDrag);

        // Clicking directly on the track jumps to that horizontal position
        track.addEventListener('click', (event) => {
            if (event.target === thumb) return;
            const rect = track.getBoundingClientRect();
            const clickRatio = Math.min(1, Math.max(0, (event.clientX - rect.left) / Math.max(1, rect.width)));
            const maxScroll = Math.max(0, container.scrollWidth - container.clientWidth);
            container.scrollTo({ left: clickRatio * maxScroll, behavior: 'smooth' });
        });

        container.addEventListener('scroll', sync, { passive: true });

        if (typeof ResizeObserver !== 'undefined') {
            const ro = new ResizeObserver(() => window.requestAnimationFrame(sync));
            ro.observe(container);
            const tableEl = container.querySelector('table');
            if (tableEl) {
                ro.observe(tableEl);
            }
        }

        window.requestAnimationFrame(sync);
    }

    function scanTables() {
        document.querySelectorAll('.fi-ta-content-ctn').forEach(enhanceTableContainer);
    }

    let scanQueued = false;
    function scheduleScan() {
        if (scanQueued) return;
        scanQueued = true;
        window.requestAnimationFrame(() => {
            scanQueued = false;
            scanTables();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scanTables);
    } else {
        scanTables();
    }

    document.addEventListener('livewire:navigated', scheduleScan);
    window.addEventListener('resize', scheduleScan, { passive: true });

    if (typeof MutationObserver !== 'undefined') {
        const observer = new MutationObserver(scheduleScan);
        observer.observe(document.body, { childList: true, subtree: true });
    }
})();
</script>
