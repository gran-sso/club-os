@props([
    'wireMethod' => 'scanCardToken',
    'label' => 'Webcam QR',
    'buttonClass' => 'px-3 py-2 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 text-xs font-extrabold cursor-pointer shrink-0 inline-flex items-center gap-1.5 transition',
])

<div class="inline-block"
    x-data="{
        open: false,
        scanning: false,
        errorMsg: '',
        statusText: 'Initializing camera...',
        facingMode: 'environment',
        hasMultipleCameras: false,
        stream: null,
        rafId: null,
        lastScanAt: 0,
        lastDecoded: '',

        async startScanner() {
            this.open = true;
            this.errorMsg = '';
            this.statusText = 'Requesting camera access...';
            this.stopStreamOnly();

            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                this.errorMsg = 'Camera access requires HTTPS or localhost in a supported browser.';
                return;
            }

            try {
                const devices = await navigator.mediaDevices.enumerateDevices().catch(() => []);
                this.hasMultipleCameras = devices.filter(d => d.kind === 'videoinput').length > 1;

                this.stream = await navigator.mediaDevices.getUserMedia({
                    video: {
                        facingMode: { ideal: this.facingMode },
                        width: { ideal: 640 },
                        height: { ideal: 480 },
                    },
                    audio: false,
                });

                await this.$nextTick();
                const video = this.$refs.qrVideo;
                if (!video) return;
                video.srcObject = this.stream;
                await video.play();

                this.scanning = true;
                this.statusText = 'Hold Member Gate QR or Pass Code in front of camera';
                this.tickScan();
            } catch (e) {
                this.errorMsg = 'Unable to open camera (' + (e && e.message ? e.message : 'permission denied') + ').';
                this.stopStreamOnly();
            }
        },

        toggleCamera() {
            this.facingMode = this.facingMode === 'environment' ? 'user' : 'environment';
            this.startScanner();
        },

        tickScan() {
            if (!this.open || !this.scanning) return;
            const video = this.$refs.qrVideo;
            const canvas = this.$refs.qrCanvas;
            if (!video || !canvas) return;

            if (video.readyState === video.HAVE_ENOUGH_DATA && video.videoWidth > 0 && typeof window.decodeClubQrFrame === 'function') {
                const w = Math.min(video.videoWidth, 640);
                const h = Math.round((video.videoHeight / video.videoWidth) * w);
                canvas.width = w;
                canvas.height = h;
                const ctx = canvas.getContext('2d', { willReadFrequently: true });
                ctx.drawImage(video, 0, 0, w, h);
                const imgData = ctx.getImageData(0, 0, w, h);
                const decoded = window.decodeClubQrFrame(imgData);

                if (decoded) {
                    const now = Date.now();
                    if (decoded !== this.lastDecoded || (now - this.lastScanAt) > 1500) {
                        this.lastDecoded = decoded;
                        this.lastScanAt = now;
                        if (typeof window.playClubQrBeep === 'function') {
                            window.playClubQrBeep();
                        }
                        this.statusText = 'QR Verified — Loading member...';
                        this.closeScanner();
                        this.$wire.call('{{ $wireMethod }}', decoded);
                        return;
                    }
                }
            }

            this.rafId = setTimeout(() => requestAnimationFrame(() => this.tickScan()), 120);
        },

        stopStreamOnly() {
            this.scanning = false;
            if (this.rafId) {
                clearTimeout(this.rafId);
                this.rafId = null;
            }
            if (this.stream) {
                this.stream.getTracks().forEach(t => t.stop());
                this.stream = null;
            }
            if (this.$refs.qrVideo) {
                this.$refs.qrVideo.srcObject = null;
            }
        },

        closeScanner() {
            this.stopStreamOnly();
            this.open = false;
        }
    }"
    @keydown.escape.window="if (open) closeScanner()"
>
    <button type="button" @click="startScanner()" {{ $attributes->merge(['class' => $buttonClass]) }}
        title="Scan Member Digital Gate QR using webcam">
        <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 7V5a2 2 0 012-2h2M17 3h2a2 2 0 012 2v2M21 17v2a2 2 0 01-2 2h-2M7 21H5a2 2 0 01-2-2v-2M7 12h10M12 7v10" />
        </svg>
        <span>{{ $label }}</span>
    </button>

    <template x-teleport="body">
        <div x-show="open" x-cloak
            class="fixed inset-0 z-[90] flex items-center justify-center p-4 bg-slate-950/75 backdrop-blur-xs">
            <div @click.outside="closeScanner()"
                class="w-full max-w-md bg-white rounded-2xl border border-slate-200 shadow-2xl overflow-hidden text-xs">
                <div class="px-4 py-3 bg-slate-900 text-white flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                        <span class="font-extrabold tracking-wide uppercase">Live Webcam QR Scanner</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button x-show="hasMultipleCameras" type="button" @click="toggleCamera()"
                            class="px-2.5 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-[11px] font-bold text-amber-300 cursor-pointer">
                            Flip Camera
                        </button>
                        <button type="button" @click="closeScanner()"
                            class="w-7 h-7 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white font-bold text-base leading-none cursor-pointer">
                            &times;
                        </button>
                    </div>
                </div>

                <div class="p-4 space-y-3">
                    <template x-if="errorMsg">
                        <div class="p-3 rounded-xl bg-rose-50 border border-rose-300 text-rose-900 font-semibold">
                            <span x-text="errorMsg"></span>
                        </div>
                    </template>

                    <div class="relative rounded-2xl overflow-hidden bg-slate-950 aspect-video flex items-center justify-center">
                        <video x-ref="qrVideo" autoplay playsinline muted class="w-full h-full object-cover"></video>
                        <canvas x-ref="qrCanvas" class="hidden"></canvas>
                        <div class="pointer-events-none absolute inset-0 flex items-center justify-center">
                            <div class="w-44 h-44 rounded-2xl border-2 border-amber-400/90 shadow-[0_0_0_9999px_rgba(2,6,23,0.35)]"></div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between text-[11px] text-slate-600">
                        <span x-text="statusText" class="font-semibold"></span>
                        <button type="button" @click="closeScanner()"
                            class="px-3 py-1.5 rounded-lg border border-slate-300 font-bold text-slate-700 hover:bg-slate-50 cursor-pointer">
                            Cancel
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </template>
</div>
