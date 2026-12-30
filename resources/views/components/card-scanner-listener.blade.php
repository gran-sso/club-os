@props([
    'wireMethod' => 'scanCardToken',
    'ignoreSelector' => '[data-card-scan-ignore]',
    'cooldownMs' => 1500,
    'maxIntervalMs' => 50,
    'minLength' => 5,
])

<div
    x-data="{
        buffer: '',
        lastKeyTs: 0,
        captureStartedInsideInput: false,
        snapshotBeforeBurst: '',
        activeInputEl: null,
        lastScannedToken: '',
        lastScannedTs: 0,
        scanning: false,
        maxIntervalMs: {{ (int) $maxIntervalMs }},
        minLength: {{ (int) $minLength }},
        cooldownMs: {{ (int) $cooldownMs }},
        handleCardKeydown(e) {
            if (e.ctrlKey || e.metaKey || e.altKey) return;
            if (e.target && e.target.closest('{{ $ignoreSelector }}')) return;

            const now = performance.now();
            const isPrintable = e.key && e.key.length === 1;
            const isEnter = e.key === 'Enter';

            if (!isPrintable && !isEnter) {
                if (['Shift', 'CapsLock'].includes(e.key)) return;
                this.resetBuffer();
                return;
            }

            if (isPrintable) {
                const isFirstChar = this.buffer.length === 0 || (now - this.lastKeyTs) > this.maxIntervalMs;
                if (isFirstChar) {
                    this.buffer = e.key;
                    const tag = (e.target?.tagName || '').toUpperCase();
                    this.captureStartedInsideInput = ['INPUT', 'TEXTAREA'].includes(tag);
                    if (this.captureStartedInsideInput && e.target) {
                        this.activeInputEl = e.target;
                        const currentVal = String(e.target.value || '');
                        this.snapshotBeforeBurst = currentVal;
                    } else {
                        this.activeInputEl = null;
                        this.snapshotBeforeBurst = '';
                    }
                } else {
                    this.buffer += e.key;
                }
                this.lastKeyTs = now;
                return;
            }

            // Enter pressed: verify rapid burst scan signature and length
            if (isEnter && this.buffer.length >= this.minLength && (now - this.lastKeyTs) <= (this.maxIntervalMs * 2)) {
                const rawToken = this.buffer.trim();
                const startedInsideInput = this.captureStartedInsideInput;
                const inputEl = this.activeInputEl;
                const priorVal = this.snapshotBeforeBurst;
                this.resetBuffer();

                // Require typical card/pass token shape so short fast words are never intercepted
                if (!/^[%;]?[A-Za-z0-9_\-]{5,64}\??$/.test(rawToken)) {
                    return;
                }

                e.preventDefault();
                e.stopPropagation();

                // Restore any input field that leaked burst keystrokes while user had focus elsewhere (e.g. item search)
                if (startedInsideInput && inputEl && typeof inputEl.value === 'string') {
                    inputEl.value = priorVal;
                    inputEl.dispatchEvent(new Event('input', { bubbles: true }));
                }

                // Cooldown / duplicate scan guard
                const epochNow = Date.now();
                if (this.scanning || (this.lastScannedToken === rawToken && (epochNow - this.lastScannedTs) < this.cooldownMs)) {
                    return;
                }

                this.lastScannedToken = rawToken;
                this.lastScannedTs = epochNow;
                this.scanning = true;

                const wire = this.$wire || (typeof $wire !== 'undefined' ? $wire : null);
                if (wire && typeof wire['{{ $wireMethod }}'] === 'function') {
                    Promise.resolve(wire['{{ $wireMethod }}'](rawToken))
                        .finally(() => { this.scanning = false; });
                } else {
                    this.scanning = false;
                }
            } else if (isEnter) {
                this.resetBuffer();
            }
        },
        resetBuffer() {
            this.buffer = '';
            this.lastKeyTs = 0;
            this.captureStartedInsideInput = false;
            this.snapshotBeforeBurst = '';
            this.activeInputEl = null;
        }
    }"
    x-on:keydown.window.capture="handleCardKeydown($event)"
    class="hidden"
    aria-hidden="true"
></div>
