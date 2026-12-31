import QRCode from 'qrcode';

/**
 * Render a scannable SVG QR code into an element when server-side SVG is unavailable
 * or when a dynamic Livewire payload updates client-side.
 */
window.renderClubQr = async function (el, payload) {
    if (!el || !payload) return;
    if (el.querySelector('svg[data-qr-ssr="1"]')) {
        return;
    }
    if (el.dataset.qrRendered === payload && el.querySelector('svg')) {
        return;
    }

    try {
        const svg = await QRCode.toString(payload, {
            type: 'svg',
            margin: 1,
            color: {
                dark: '#0f172a',
                light: '#ffffff',
            },
        });
        el.innerHTML = svg.replace(
            '<svg ',
            '<svg class="w-full h-full block" role="img" aria-label="Scannable Security Gate QR Code" '
        );
        el.dataset.qrRendered = payload;
    } catch (_) {
        // Keep existing content safely on unexpected canvas/SVG error
    }
};

function scanAllClubQrTargets() {
    document.querySelectorAll('[data-qr-payload]').forEach((el) => {
        window.renderClubQr(el, el.getAttribute('data-qr-payload'));
    });
}

document.addEventListener('DOMContentLoaded', scanAllClubQrTargets);
document.addEventListener('livewire:navigated', scanAllClubQrTargets);
document.addEventListener('livewire:init', () => {
    if (window.Livewire && typeof window.Livewire.hook === 'function') {
        window.Livewire.hook('morph.updated', () => {
            requestAnimationFrame(scanAllClubQrTargets);
        });
    }
});
