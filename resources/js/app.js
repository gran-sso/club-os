import QRCode from 'qrcode';
import jsQR from 'jsqr';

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
        // Keep existing content safely on unexpected SVG error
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

/**
 * Universal client-side QR frame decoder (works across Safari, Chrome, Edge, Firefox).
 */
window.decodeClubQrFrame = function (imageData) {
    if (!imageData) return null;
    const hit = jsQR(imageData.data, imageData.width, imageData.height, {
        inversionAttempts: 'dontInvert',
    });
    return hit && hit.data ? String(hit.data).trim() : null;
};

/**
 * Subtle Web Audio confirmation beep when a QR code is scanned.
 */
window.playClubQrBeep = function () {
    try {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        const ctx = new Ctx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.value = 880;
        gain.gain.value = 0.06;
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.09);
        setTimeout(() => ctx.close().catch(() => {}), 200);
    } catch (_) {}
};
