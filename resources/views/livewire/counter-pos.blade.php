<div x-data="{
        isSubmitting: false,
        highlightedItemIdx: 0,
        highlightedCustIdx: 0,
        highlightedServingIdx: 0,
        getWire() {
            return this.$wire || (typeof $wire !== 'undefined' ? $wire : null);
        },
        getProp(name) {
            const w = this.getWire();
            if (!w) return null;
            if (typeof w.get === 'function') {
                const val = w.get(name);
                if (val !== undefined) return val;
            }
            return w[name];
        },
        navigateItems(direction) {
            if (this.getProp('showServingModal')) {
                this.navigateServings(direction);
                return;
            }
            const results = this.getProp('itemSearchResults');
            if (!results || results.length === 0) return;
            const count = results.length;
            if (direction === 'down') {
                this.highlightedItemIdx = (this.highlightedItemIdx + 1) % count;
            } else {
                this.highlightedItemIdx = (this.highlightedItemIdx - 1 + count) % count;
            }
            this.getWire()?.set('highlightedItemIndex', this.highlightedItemIdx, false);
            this.scrollActiveIntoView('item-result-' + this.highlightedItemIdx);
        },
        selectItem() {
            if (this.getProp('showServingModal')) {
                this.selectServing();
                return;
            }
            const input = this.$refs.itemSearchInput || document.getElementById('item-search-input');
            const activeEl = document.getElementById('item-result-' + this.highlightedItemIdx);
            if (activeEl) {
                if (input) {
                    input.value = '';
                }
                activeEl.click();
                this.highlightedItemIdx = 0;
                return;
            }
            const results = this.getProp('itemSearchResults');
            if (results && results.length > 0) {
                const item = results[this.highlightedItemIdx] || results[0];
                if (item) {
                    if (input) {
                        input.value = '';
                    }
                    if (item.has_multiple_servings) {
                        this.getWire()?.openServingModalForItem(item);
                    } else {
                        this.getWire()?.addToCart(item.tariff_id);
                        this.getWire()?.set('itemSearch', '');
                        this.getWire()?.set('itemSearchResults', []);
                        this.highlightedItemIdx = 0;
                    }
                    return;
                }
            }
            const query = this.getProp('itemSearch');
            if (query && query.trim().length > 0) {
                if (input) {
                    input.value = '';
                }
                this.getWire()?.selectHighlightedItem();
            }
        },
        navigateCustomers(direction) {
            if (this.getProp('showServingModal')) {
                this.navigateServings(direction);
                return;
            }
            const results = this.getProp('customerSearchResults');
            if (!results || results.length === 0) return;
            const count = results.length;
            if (direction === 'down') {
                this.highlightedCustIdx = (this.highlightedCustIdx + 1) % count;
            } else {
                this.highlightedCustIdx = (this.highlightedCustIdx - 1 + count) % count;
            }
            this.getWire()?.set('highlightedCustomerIndex', this.highlightedCustIdx, false);
            this.scrollActiveIntoView('cust-result-' + this.highlightedCustIdx);
        },
        selectCustomer() {
            if (this.getProp('showServingModal')) {
                this.selectServing();
                return;
            }
            const activeEl = document.getElementById('cust-result-' + this.highlightedCustIdx);
            if (activeEl) {
                activeEl.click();
                this.highlightedCustIdx = 0;
                return;
            }
            const results = this.getProp('customerSearchResults');
            if (results && results.length > 0) {
                const match = results[this.highlightedCustIdx] || results[0];
                if (match) {
                    if ((match.type || 'member') === 'room_guest') {
                        this.getWire()?.selectRoomGuest(match.id);
                    } else if (match.type === 'guest') {
                        this.getWire()?.selectSavedGuest(match.id);
                    } else {
                        this.getWire()?.selectCustomerById(match.id);
                    }
                    this.getWire()?.set('customerSearchResults', []);
                    this.highlightedCustIdx = 0;
                    return;
                }
            }
            this.getWire()?.searchMember();
        },
        navigateServings(direction) {
            const options = this.getProp('servingItemOptions');
            if (!options || options.length === 0) return;
            const count = options.length;
            if (direction === 'down') {
                this.highlightedServingIdx = (this.highlightedServingIdx + 1) % count;
            } else {
                this.highlightedServingIdx = (this.highlightedServingIdx - 1 + count) % count;
            }
            this.getWire()?.set('highlightedServingIndex', this.highlightedServingIdx, false);
            this.scrollActiveIntoView('serving-option-' + this.highlightedServingIdx);
        },
        selectServing() {
            const options = this.getProp('servingItemOptions');
            if (options && options.length > 0) {
                const opt = options[this.highlightedServingIdx] || options[0];
                if (opt && opt.tariff_id) {
                    this.getWire()?.selectServingAndAddToCart(opt.tariff_id);
                    this.highlightedServingIdx = 0;
                    return;
                }
            }
            const activeEl = document.getElementById('serving-option-' + this.highlightedServingIdx);
            if (activeEl) {
                activeEl.click();
                this.highlightedServingIdx = 0;
            }
        },
        selectServingByIndex(idx) {
            const options = this.getProp('servingItemOptions');
            if (options && options[idx] && options[idx].tariff_id) {
                this.getWire()?.selectServingAndAddToCart(options[idx].tariff_id);
                this.highlightedServingIdx = 0;
            }
        },
        scrollActiveIntoView(id) {
            this.$nextTick(() => {
                const el = document.getElementById(id);
                if (el) {
                    el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                }
            });
        },
        handleGlobalKeydown(e) {
            const wire = this.getWire();
            if (!wire) return;

            // 0. ERROR DIALOG BOX HANDLING (Enter, Esc, Space dismisses the alert dialog)
            if (this.getProp('errorMessage')) {
                if (e.key === 'Escape' || e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    wire.set('errorMessage', null);
                    return;
                }
                // Intercept other keypresses while error alert is active
                return;
            }

            // If shift is closed, disable billing shortcuts
            if (!this.getProp('activeShift')) {
                if (e.key === 'Escape') {
                    if (this.getProp('successMessage')) {
                        wire.set('successMessage', null);
                    }
                }
                return;
            }

            // Close Shift Modal Key Handling
            if (this.getProp('showCloseShiftModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeCloseShiftModal();
                    return;
                }
                return;
            }

            // 1. RECEIPT PREVIEW MODAL (P to Print, H to Park Tab, Enter / Esc to Close)
            if (this.getProp('showReceiptModal')) {
                if (e.key === 'p' || e.key === 'P') {
                    e.preventDefault();
                    window.print();
                    return;
                }
                if (e.key === 'h' || e.key === 'H') {
                    if (this.getProp('isTableCheckReceipt')) {
                        e.preventDefault();
                        wire.holdCurrentCart();
                        wire.closeReceiptModal();
                        return;
                    }
                }
                if (e.key === 'Enter' || e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeReceiptModal();
                    return;
                }
                return;
            }

            // WALLET RECHARGE MODAL (Esc to close)
            if (this.getProp('showRechargeModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeRechargeModal();
                    return;
                }
                return;
            }

            // PETTY-CASH EXPENSE MODAL (Esc to close)
            if (this.getProp('showPettyCashModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closePettyCashModal();
                    return;
                }
                return;
            }

            // SHIFT ACTIVITY & SUMMARY MODAL (Esc to close, P to print handover slip)
            if (this.getProp('showShiftSummaryModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeShiftSummaryModal();
                    return;
                }
                if (e.key === 'p' || e.key === 'P') {
                    e.preventDefault();
                    wire.printCurrentShiftSummarySlip();
                    return;
                }
                return;
            }

            // 2. PAYMENT CONFIRMATION MODAL (1/2/3 Tender Switch, Enter to Settle, Esc to Cancel)
            if (this.getProp('showPaymentConfirmModal')) {
                const isTypingInInput = ['INPUT', 'TEXTAREA'].includes(e.target?.tagName);
                if (!isTypingInInput) {
                    if (e.key === '1') {
                        e.preventDefault();
                        wire.selectPendingTender('prepaid');
                        return;
                    }
                    if (e.key === '2') {
                        e.preventDefault();
                        wire.selectPendingTender('cash');
                        return;
                    }
                    if (e.key === '3') {
                        e.preventDefault();
                        wire.selectPendingTender('digital');
                        return;
                    }
                }
                if (e.key === 'Enter') {
                    e.preventDefault();
                    if (!this.isSubmitting) {
                        this.isSubmitting = true;
                        wire.confirmCheckout().finally(() => { this.isSubmitting = false; });
                    }
                    return;
                }
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closePaymentConfirmModal();
                    return;
                }
                return;
            }

            // HOLD TAB CONFIRM MODAL (Enter to confirm hold, Esc to cancel)
            if (this.getProp('showHoldTabModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeHoldTabModal();
                    return;
                }
                if (e.key === 'Enter' && !this.isSubmitting) {
                    e.preventDefault();
                    this.isSubmitting = true;
                    wire.holdCurrentCart().finally(() => { this.isSubmitting = false; });
                    return;
                }
                return;
            }

            // HELD TABS LIST MODAL (Esc to close)
            if (this.getProp('showHeldTabsListModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeHeldTabsListModal();
                    return;
                }
                return;
            }

            // UNSETTLED WALK-OUT RECORDING MODAL (Esc to cancel)
            if (this.getProp('showUnsettledWalkoutModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeUnsettledWalkoutModal();
                    return;
                }
                return;
            }

            // OUTSTANDING WALK-OUT DUES SETTLEMENT MODAL (Esc to dismiss)
            if (this.getProp('showOutstandingDuesModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeOutstandingDuesModal();
                    return;
                }
                return;
            }

            // EXISTING ACTIVE RUNNING TAB DETECTED PROMPT MODAL (Enter to resume, Esc to dismiss/start fresh)
            if (this.getProp('showExistingTabPromptModal')) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    wire.resumePromptTab();
                    return;
                }
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.dismissExistingTabPrompt();
                    return;
                }
                return;
            }

            // 3. MULTI-SERVING SELECTION MODAL (1, 2, 3, Arrow Keys, Enter, Esc)
            if (this.getProp('showServingModal')) {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    wire.closeServingModal();
                    return;
                }
                if (['1', '2', '3'].includes(e.key)) {
                    e.preventDefault();
                    const idx = parseInt(e.key) - 1;
                    const options = this.getProp('servingItemOptions');
                    if (options && options[idx] && options[idx].tariff_id) {
                        wire.selectServingAndAddToCart(options[idx].tariff_id);
                    }
                    return;
                }
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    this.navigateServings('down');
                    return;
                }
                if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    this.navigateServings('up');
                    return;
                }
                if (e.key === 'Enter') {
                    e.preventDefault();
                    this.selectServing();
                    return;
                }
                return;
            }

            // 4. ACTIVE ITEM AUTOCOMPLETE (Arrow Keys, Enter)
            const itemResults = this.getProp('itemSearchResults');
            if (itemResults && itemResults.length > 0) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    this.navigateItems('down');
                    return;
                }
                if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    this.navigateItems('up');
                    return;
                }
                if (e.key === 'Enter') {
                    e.preventDefault();
                    this.selectItem();
                    return;
                }
            }

            // 5. ACTIVE CUSTOMER AUTOCOMPLETE (Arrow Keys, Enter)
            const custResults = this.getProp('customerSearchResults');
            if (custResults && custResults.length > 0) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    this.navigateCustomers('down');
                    return;
                }
                if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    this.navigateCustomers('up');
                    return;
                }
                if (e.key === 'Enter') {
                    e.preventDefault();
                    this.selectCustomer();
                    return;
                }
            }

            // 6. CART QUANTITY ROW NAVIGATION (When focused in a .cart-qty-input)
            if (document.activeElement?.classList?.contains('cart-qty-input')) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    const inputs = Array.from(document.querySelectorAll('.cart-qty-input'));
                    const idx = inputs.indexOf(document.activeElement);
                    if (idx !== -1 && idx < inputs.length - 1) {
                        inputs[idx + 1].focus();
                        inputs[idx + 1].select();
                    }
                    return;
                }
                if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    const inputs = Array.from(document.querySelectorAll('.cart-qty-input'));
                    const idx = inputs.indexOf(document.activeElement);
                    if (idx > 0) {
                        inputs[idx - 1].focus();
                        inputs[idx - 1].select();
                    }
                    return;
                }
            }

            // 7. ESCAPE KEY (Cascading Clear: Quantity Input -> Autocomplete/Search -> Cart Clear -> Messages)
            if (e.key === 'Escape') {
                e.preventDefault();

                // If currently editing a cart quantity input, blur and return focus to item search
                if (document.activeElement?.classList?.contains('cart-qty-input')) {
                    document.activeElement.blur();
                    const itemInput = this.$refs.itemSearchInput || document.getElementById('item-search-input');
                    itemInput?.focus();
                    return;
                }

                // If customer search input is active or focused, clear customer search first
                const isCustFocused = document.activeElement === this.$refs.customerSearchInput || document.activeElement?.id === 'customer-search-input';
                if (isCustFocused) {
                    const custQuery = this.getProp('searchQuery');
                    if ((custResults && custResults.length > 0) || (custQuery && custQuery.length > 0)) {
                        wire.set('customerSearchResults', []);
                        wire.set('searchQuery', '');
                        this.highlightedCustIdx = 0;
                        document.activeElement?.blur();
                        return;
                    }
                }

                // If item search autocomplete or search query has text, clear it
                const itemSearch = this.getProp('itemSearch');
                if ((itemResults && itemResults.length > 0) || (itemSearch && itemSearch.length > 0)) {
                    wire.set('itemSearchResults', []);
                    wire.set('itemSearch', '');
                    this.highlightedItemIdx = 0;
                    return;
                }

                // If customer search autocomplete or search query has text, clear it
                const custQuery = this.getProp('searchQuery');
                if (custResults && custResults.length > 0) {
                    wire.set('customerSearchResults', []);
                    this.highlightedCustIdx = 0;
                    return;
                }
                if (custQuery && custQuery.length > 0) {
                    wire.set('searchQuery', '');
                    return;
                }

                // If cart has items, CLEAR CART!
                const cart = this.getProp('cart');
                const hasCart = cart && (Array.isArray(cart) ? cart.length > 0 : Object.keys(cart).length > 0);
                if (hasCart) {
                    wire.clearCart();
                    return;
                }

                // Dismiss any alerts/messages if present
                if (this.getProp('errorMessage')) {
                    wire.set('errorMessage', null);
                }
                if (this.getProp('successMessage')) {
                    wire.set('successMessage', null);
                }

                // Blur any focused element
                if (document.activeElement && ['INPUT', 'BUTTON'].includes(document.activeElement.tagName)) {
                    document.activeElement.blur();
                }
                return;
            }

            if (e.altKey && (e.key === 'w' || e.key === 'W')) {
                const barWalkupTrigger = document.getElementById('bar-walkup-btn') || document.getElementById('bar-back-to-tables-btn');
                if (barWalkupTrigger) {
                    e.preventDefault();
                    wire.openWalkUpBarOrder();
                    return;
                }
            }

            // 8. FUNCTION KEYS (Standard Ready Billing State)
            if (e.key === 'F2') {
                e.preventDefault();
                const input = this.$refs.customerSearchInput || document.getElementById('customer-search-input');
                if (input) {
                    input.focus();
                    input.select();
                } else if (document.getElementById('bar-walkup-btn')) {
                    wire.openWalkUpBarOrder();
                }
                return;
            }
            if (e.key === 'F3') {
                e.preventDefault();
                const input = this.$refs.itemSearchInput || document.getElementById('item-search-input');
                input?.focus();
                input?.select();
                return;
            }
            if (e.key === 'F4') {
                e.preventDefault();
                const firstQty = document.querySelector('.cart-qty-input');
                if (firstQty) {
                    firstQty.focus();
                    firstQty.select();
                }
                return;
            }
            if (e.key === 'F6') {
                e.preventDefault();
                if (this.getProp('barGridView') === 'order') {
                    // Check if bar counter mode via DOM / property? Standard POS keeps openHoldTabModal unless bar OT button exists
                    const otBtn = document.getElementById('bar-print-ot-btn');
                    if (otBtn) {
                        wire.printOrderTicketAndParkTab();
                        return;
                    }
                }
                wire.openHoldTabModal();
                return;
            }
            if (e.key === 'F7') {
                e.preventDefault();
                wire.printCurrentCartTableCheck();
                return;
            }
            if (e.key === 'F8') {
                e.preventDefault();
                wire.openSettleBillModal();
                return;
            }
            if (e.key === 'F9') {
                e.preventDefault();
                wire.initiateCheckout('cash');
                return;
            }
            if (e.key === 'F10') {
                e.preventDefault();
                wire.initiateCheckout('digital');
                return;
            }

            // 9. DELETE KEY (Reset selected member when not actively typing in a text field)
            if (e.key === 'Delete' && !['INPUT', 'TEXTAREA'].includes(e.target?.tagName)) {
                if (this.getProp('selectedMember')) {
                    e.preventDefault();
                    wire.resetMember();
                    return;
                }
            }
        }
    }" x-init="
        $watch('$wire.itemSearchResults', () => { highlightedItemIdx = 0; });
        $watch('$wire.customerSearchResults', () => { highlightedCustIdx = 0; });
        $watch('$wire.servingItemOptions', () => { highlightedServingIdx = 0; });
        $watch('$wire.showServingModal', value => {
            if (value) {
                highlightedServingIdx = 0;
                $nextTick(() => {
                    document.activeElement?.blur();
                    const dlg = document.getElementById('serving-modal-dialog');
                    dlg?.focus();
                });
            }
        });
    " x-on:keydown.window="handleGlobalKeydown($event)"
    x-on:focus-item-search.window="$nextTick(() => { $refs.itemSearchInput?.focus(); $refs.itemSearchInput?.select(); })"
    x-on:focus-customer-search.window="$nextTick(() => { $refs.customerSearchInput?.focus(); $refs.customerSearchInput?.select(); })"
    class="max-w-[1520px] mx-auto px-3 sm:px-5 lg:px-6 py-3 pb-14 w-full space-y-3">

    <!-- Subtle Floating Auto-Dismiss Toast -->
    @if ($successMessage)
        <div wire:key="pos-toast-{{ md5($successMessage) }}"
            x-data="{ visible: true }"
            x-init="setTimeout(() => { visible = false; setTimeout(() => $wire.set('successMessage', null), 200); }, 3200)"
            x-show="visible"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 translate-y-2"
            x-transition:enter-end="opacity-100 translate-y-0"
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="opacity-100 translate-y-0"
            x-transition:leave-end="opacity-0 translate-y-2"
            class="fixed bottom-12 right-4 z-[65] max-w-sm px-3.5 py-2 rounded-xl bg-slate-900/90 backdrop-blur-sm border border-emerald-400/40 text-white flex items-center justify-between gap-2.5 shadow-lg {{ $showReceiptModal ? 'print:hidden' : '' }}"
            role="alert">
            <div class="flex items-center gap-2 min-w-0">
                <span
                    class="w-4 h-4 rounded-full bg-emerald-500/25 border border-emerald-400/50 flex items-center justify-center text-emerald-300 font-bold text-[10px] shrink-0">
                    ✓</span>
                <div class="font-medium text-xs leading-snug text-slate-100 truncate">{{ $successMessage }}</div>
            </div>
            <button type="button" wire:click="$set('successMessage', null)" @click="visible = false"
                class="text-slate-400 hover:text-white text-sm font-bold leading-none cursor-pointer shrink-0"
                aria-label="Dismiss notification">×</button>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- ERROR ALERT DIALOGUE BOX (MODAL)           -->
    <!-- ========================================== -->
    @if ($errorMessage)
        <div class="fixed inset-0 z-[70] flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in"
            role="alertdialog" aria-modal="true" aria-labelledby="error-modal-title"
            @click.self="$wire.set('errorMessage', null)"
            @keydown.escape.window="$wire.set('errorMessage', null)">
            <div
                class="bg-white rounded-3xl max-w-md w-full shadow-2xl border border-rose-200 p-6 space-y-4 text-center transform transition-all scale-100 animate-scale-up">
                <!-- Glowing Alert Icon -->
                <div
                    class="w-16 h-16 rounded-2xl bg-rose-100 text-rose-600 border border-rose-200 flex items-center justify-center mx-auto shadow-inner">
                    <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                            d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                    </svg>
                </div>

                <!-- Title & Message -->
                <div class="space-y-1.5">
                    <h3 id="error-modal-title" class="text-lg font-extrabold text-slate-900 tracking-tight">
                        Transaction Alert
                    </h3>
                    <div
                        class="p-3.5 bg-rose-50/80 rounded-2xl border border-rose-200/80 text-rose-950 font-semibold text-sm leading-relaxed">
                        {{ $errorMessage }}
                    </div>
                </div>

                <!-- Dismiss Button -->
                <div class="pt-2">
                    <button type="button" wire:click="$set('errorMessage', null)" @click="$wire.set('errorMessage', null)"
                        autofocus
                        class="w-full py-3 bg-gradient-to-r from-rose-600 to-rose-700 hover:from-rose-700 hover:to-rose-800 active:scale-[0.98] text-white font-bold text-sm rounded-xl transition shadow-lg shadow-rose-600/25 flex items-center justify-center gap-2 cursor-pointer">
                        <span>Acknowledge & Continue</span>
                        <kbd
                            class="px-2 py-0.5 text-xs font-mono bg-rose-900/60 rounded text-rose-100 border border-rose-500/40">↵
                            Enter or Esc</kbd>
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- 1. SHIFT STATUS & WORKSPACE GATEWAY -->
    <!-- ========================================== -->
    @if (!$activeShift)
        <!-- CLEAN, DISTRACTION-FREE OPEN COUNTER SHIFT GATEWAY -->
        <div class="min-h-[70vh] flex items-center justify-center py-6 sm:py-12">
            <div
                class="bg-white border border-slate-200/90 rounded-3xl p-8 sm:p-10 shadow-xl text-center max-w-lg w-full space-y-6 animate-fade-in">
                <!-- Icon & Header -->
                <div
                    class="w-16 h-16 rounded-2xl bg-amber-50 border border-amber-200 flex items-center justify-center mx-auto text-amber-700 text-3xl font-bold shadow-2xs">
                    💼
                </div>
                <div>
                    <h2 class="text-2xl font-bold text-slate-900 tracking-tight">Open Counter Shift</h2>
                    <p class="text-xs text-slate-500 mt-1.5 leading-relaxed">
                        Welcome, <strong class="text-slate-800">{{ auth()->user()->name }}</strong>. Select your assigned
                        counter and declare opening cash to begin billing.
                    </p>
                </div>

                <!-- Form -->
                <form wire:submit.prevent="openShift" class="space-y-5 text-left pt-2">
                    <div>
                        <label for="select-counter-input"
                            class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Assigned Billing Counter
                        </label>
                        <select id="select-counter-input" wire:model="selectedCounterId"
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-3 text-slate-900 text-sm font-semibold focus:bg-white focus:ring-2 focus:ring-amber-500 focus:border-amber-500 focus:outline-none transition-colors">
                            @foreach ($counters as $cnt)
                                <option value="{{ $cnt->id }}">{{ $cnt->name }} ({{ $cnt->code }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="opening-cash-input"
                            class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Opening Cash (₹)
                        </label>
                        <div class="relative">
                            <span
                                class="absolute left-4 top-3.5 text-slate-400 font-mono font-bold text-base pointer-events-none">₹</span>
                            <input type="number" id="opening-cash-input" step="10" wire:model="openingFloat" autofocus
                                class="w-full bg-slate-50 border border-slate-300 rounded-xl pl-9 pr-4 py-3 text-slate-900 font-mono font-bold text-base focus:bg-white focus:ring-2 focus:ring-amber-500 focus:border-amber-500 focus:outline-none transition-colors">
                        </div>
                        <span class="text-[11px] text-slate-400 mt-1.5 block">Standard opening cash in drawer:
                            ₹2,000.00</span>
                    </div>

                    <button type="submit"
                        class="w-full py-3.5 px-5 bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold text-sm rounded-xl shadow-md shadow-amber-500/20 active:scale-98 transition-all cursor-pointer flex items-center justify-center gap-2">
                        <span>Open Shift & Start Counter</span>
                        <kbd
                            class="px-1.5 py-0.5 rounded bg-white/80 text-slate-950 border border-amber-600 font-mono text-[11px] shadow-2xs font-bold">↵
                            Enter</kbd>
                    </button>

                    <div class="pt-4 border-t border-slate-100 text-center text-xs text-slate-500">
                        <span>Powered by</span>
                        <a href="https://www.skysysonline.com/" target="_blank" rel="noopener noreferrer" class="font-bold text-amber-600 hover:text-amber-700 hover:underline transition-colors">Skysys</a>
                    </div>
                </form>
            </div>
        </div>
    @else
        <!-- Outstanding Unsettled Walk-Out Dues Warning Alert Banner -->
        @if ($hasOutstandingUnsettledBills)
            <div class="p-3.5 rounded-2xl bg-rose-50 border-2 border-rose-500 text-rose-950 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-md animate-fade-in">
                <div class="flex items-start gap-3">
                    <div class="w-9 h-9 rounded-xl bg-rose-600 text-white flex items-center justify-center shrink-0 font-bold text-base shadow-xs">
                        ⚠️
                    </div>
                    <div>
                        <h4 class="font-black text-xs sm:text-sm uppercase tracking-wide text-rose-900 flex items-center gap-2">
                            <span>ORDERING LOCKED: Outstanding Walk-Out Dues</span>
                            <span class="px-2 py-0.5 rounded-full bg-rose-200 text-rose-900 font-mono text-xs font-bold">
                                ₹{{ number_format($outstandingTotalPaise / 100, 2) }}
                            </span>
                        </h4>
                        <p class="text-xs text-rose-800 mt-0.5">
                            <strong>{{ $selectedMember?->person?->full_name ?? ($selectedGuest?->name ?? 'Customer') }}</strong> has {{ count($outstandingBillsList) }} unpaid walk-out bill(s) on record. Under Club By-Laws, this balance must be cleared before placing any new order.
                        </p>
                    </div>
                </div>
                <button type="button" wire:click="openOutstandingDuesModal"
                    class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-white font-extrabold text-xs shadow-sm cursor-pointer shrink-0 transition flex items-center gap-1.5 active:scale-95">
                    <span>Review &amp; Settle Dues Now</span>
                    <span>→</span>
                </button>
            </div>
        @endif

        @if ($isBarTableGridMode && $barGridView === 'tables')
            <!-- ========================================== -->
            <!-- BAR TABLE GRID DASHBOARD (COMPACT TOUCH)   -->
            <!-- ========================================== -->
            <div aria-label="Bar Tables Grid" class="{{ $showReceiptModal ? 'print:hidden' : '' }} space-y-2.5">
                <div class="flex flex-wrap items-center justify-between gap-2.5 bg-white border border-slate-200 rounded-2xl px-3.5 py-2.5 shadow-2xs">
                    <div class="flex items-center gap-2">
                        <span class="text-lg" aria-hidden="true">🍸</span>
                        <h1 class="text-sm font-black text-slate-900 tracking-tight flex items-center gap-2 flex-wrap">
                            <span>{{ $activeShift->counter->name }}</span>
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-extrabold {{ $totalHeldTabsCount > 0 ? 'bg-amber-500 text-slate-950' : 'bg-slate-100 text-slate-600' }}">
                                {{ $totalHeldTabsCount }} {{ $totalHeldTabsCount === 1 ? 'Table' : 'Tables' }} Open
                            </span>
                        </h1>
                        <span class="text-xs text-slate-400 hidden md:inline">• Tap a table to open order or print OT</span>
                    </div>

                    <div class="flex items-center gap-1.5">
                        @if ($totalHeldTabsCount > 0)
                            <button type="button" wire:click="openHeldTabsListModal"
                                class="px-2.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold border border-slate-200 transition-colors cursor-pointer">
                                ☰ All Open ({{ $totalHeldTabsCount }})
                            </button>
                        @endif
                        <button type="button" id="bar-walkup-btn" wire:click="openWalkUpBarOrder"
                            class="px-3.5 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-amber-400 text-xs font-extrabold shadow-xs transition-all active:scale-95 cursor-pointer flex items-center gap-1.5"
                            title="Open a Walk-Up / Direct Sale without assigning a table (F2 or Alt+W)">
                            <span>＋ Walk-Up Sale</span>
                            <kbd class="px-1.5 py-0.2 rounded bg-slate-800 text-amber-300 font-mono text-[10px] border border-amber-500/40">F2</kbd>
                        </button>
                    </div>
                </div>

                <!-- Compact Equal Square Table Tiles (Fits 8-10 tables per row on desktop) -->
                <div class="grid grid-cols-3 sm:grid-cols-5 md:grid-cols-6 lg:grid-cols-8 xl:grid-cols-10 gap-2">
                    @foreach ($barTableCards as $tableCard)
                        @php
                            /** @var \App\Domain\Billing\Models\PosHeldTab|null $occTab */
                            $occTab = $tableCard['tab'];
                        @endphp
                        <button type="button" wire:click="openBarTable({{ json_encode($tableCard['label']) }})"
                            class="aspect-square rounded-xl p-2 text-left flex flex-col justify-between transition-all active:scale-97 cursor-pointer focus:outline-none focus:ring-2 focus:ring-amber-400 {{ $occTab ? 'bg-gradient-to-br from-amber-50 to-orange-50/80 hover:from-amber-100 hover:to-orange-100/80 border-2 border-amber-500 shadow-xs text-slate-950' : 'bg-white hover:bg-slate-50 border border-slate-200 hover:border-amber-400 shadow-2xs text-slate-900' }}">
                            <div class="flex items-start justify-between gap-1 w-full">
                                <span class="text-xs sm:text-sm font-black tracking-tight truncate {{ $occTab ? 'text-amber-950' : 'text-slate-900' }}">
                                    {{ $tableCard['label'] }}
                                </span>
                                @if ($occTab)
                                    <span class="px-1 py-0.2 rounded text-[9px] font-mono font-extrabold shrink-0 {{ ($occTab->ot_round_count ?? 0) > 0 ? 'bg-emerald-600 text-white' : 'bg-amber-500 text-slate-950' }}">
                                        {{ ($occTab->ot_round_count ?? 0) > 0 ? 'OT #' . $occTab->ot_round_count : 'OPEN' }}
                                    </span>
                                @else
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 mt-1 shrink-0" title="Available"></span>
                                @endif
                            </div>

                            @if ($occTab)
                                <div class="min-w-0 my-auto">
                                    <div class="font-bold text-[11px] text-slate-900 truncate leading-tight">
                                        {{ $occTab->customer_display_name }}
                                    </div>
                                    <div class="text-[10px] text-slate-600 flex items-center gap-1 mt-0.5">
                                        <span>{{ $tableCard['items_count'] }} {{ $tableCard['items_count'] === 1 ? 'item' : 'items' }}</span>
                                        @if ($tableCard['pending_ot_items'] > 0)
                                            <span class="px-1 rounded bg-rose-100 text-rose-800 font-bold text-[9px]">
                                                +{{ $tableCard['pending_ot_items'] }}
                                            </span>
                                        @endif
                                    </div>
                                </div>

                                <div class="pt-1 border-t border-amber-300/70 flex items-center justify-end w-full">
                                    <span class="font-mono font-black text-xs text-amber-950">
                                        ₹{{ number_format($occTab->total_amount, 2) }}
                                    </span>
                                </div>
                            @else
                                <div class="my-auto text-center">
                                    <span class="inline-block px-2 py-0.5 rounded-full bg-slate-100 text-slate-500 text-[10px] font-semibold">
                                        Available
                                    </span>
                                </div>
                                <div class="text-[9px] text-slate-400 font-medium text-center w-full truncate">
                                    Tap to open
                                </div>
                            @endif
                        </button>
                    @endforeach
                </div>

                @if ($otherBarTabs->isNotEmpty())
                    <div class="bg-white border border-slate-200 rounded-2xl p-3.5 shadow-2xs space-y-2">
                        <div class="text-[11px] font-black uppercase tracking-wider text-slate-600">
                            Walk-Up &amp; Other Open Tabs ({{ $otherBarTabs->count() }})
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($otherBarTabs as $oTab)
                                <button type="button" wire:click="loadHeldTab({{ $oTab->id }})"
                                    class="px-3 py-2 rounded-xl bg-amber-50 hover:bg-amber-100 border border-amber-400 text-xs font-bold text-slate-900 flex items-center gap-2 cursor-pointer transition">
                                    <span>{{ $oTab->customer_display_name }}</span>
                                    @if ($oTab->table_identifier)
                                        <span class="px-1.5 py-0.2 rounded bg-amber-200 text-amber-950 font-mono text-[10px]">{{ $oTab->table_identifier }}</span>
                                    @endif
                                    <span class="font-mono font-black text-amber-900">₹{{ number_format($oTab->total_amount, 2) }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        @else
        <!-- MAIN POS WORKSPACE (Tabs Rail when active | 1. Who | 2. Items & 3. Pay) -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-3.5 items-start {{ $showReceiptModal ? 'print:hidden' : '' }}">

            <!-- LEFT RAIL: Compact Running Tabs Sidebar (Standard POS only, when at least 1 tab exists) -->
            @if (!$isBarTableGridMode && $totalHeldTabsCount > 0)
                <aside aria-label="Running Bar Tabs" class="lg:col-span-2 space-y-2.5">
                    <div class="bg-white border border-slate-200 rounded-2xl p-2.5 shadow-2xs space-y-2">
                        <!-- Header -->
                        <div class="flex items-center justify-between gap-1.5">
                            <div class="flex items-center gap-1 min-w-0">
                                <span class="text-xs" aria-hidden="true">🍸</span>
                                <h2 class="text-[11px] font-black uppercase tracking-wider text-slate-700 truncate">Tabs</h2>
                            </div>
                            <span
                                class="px-1.5 py-0.5 rounded-full text-[10px] font-extrabold shrink-0 bg-amber-500 text-slate-950">
                                {{ $totalHeldTabsCount }} Open
                            </span>
                        </div>

                        <!-- Primary Tab Actions -->
                        <div class="flex items-center gap-1">
                            <button type="button" wire:click="openHoldTabModal"
                                class="flex-1 px-2 py-1.5 rounded-lg bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold text-[11px] shadow-2xs transition-all flex items-center justify-center gap-1 cursor-pointer">
                                <span>Hold Tab</span>
                                <kbd
                                    class="px-1 py-0.2 rounded bg-white/75 text-slate-950 font-mono text-[9px] font-bold border border-amber-600/40">F6</kbd>
                            </button>

                            @if ($activeHeldTabId)
                                <button type="button" wire:click="resetWorkspaceToNewBill"
                                    class="px-2 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[11px] border border-slate-300 transition-colors cursor-pointer shrink-0"
                                    title="Start a fresh new bill">
                                    ＋ New
                                </button>
                            @endif
                        </div>

                        <!-- Quick Live Filter for Tabs -->
                        <div class="relative">
                            <input type="text" wire:model.live.debounce.150ms="heldTabSearch"
                                placeholder="Filter tabs..."
                                aria-label="Filter open running tabs"
                                class="w-full bg-slate-50 border border-slate-200 rounded-lg pl-2.5 pr-6 py-1 text-[11px] text-slate-900 placeholder-slate-400 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:border-amber-500 focus:outline-none">
                            @if ($heldTabSearch !== '')
                                <button type="button" wire:click="$set('heldTabSearch', '')"
                                    class="absolute right-1.5 top-0.5 text-slate-400 hover:text-slate-700 text-xs font-bold leading-none p-0.5 cursor-pointer"
                                    title="Clear tab filter">×</button>
                            @endif
                        </div>

                        <!-- Stacked Running Tab Cards -->
                        <div class="space-y-1.5 max-h-[340px] lg:max-h-[calc(100vh-290px)] overflow-y-auto pr-0.5">
                            @forelse ($heldTabs as $tab)
                                <div
                                    class="flex items-stretch rounded-xl border transition-all overflow-hidden {{ $activeHeldTabId === $tab->id ? 'bg-amber-50 border-amber-500 ring-1 ring-amber-400 shadow-2xs' : 'bg-slate-50/70 hover:bg-slate-100/70 border-slate-200 hover:border-slate-300' }}">
                                    <button type="button" wire:click="loadHeldTab({{ $tab->id }})"
                                        class="flex-1 min-w-0 text-left px-2 py-1.5 cursor-pointer">
                                        <div class="flex items-center justify-between gap-1">
                                            <span class="font-bold text-[11px] text-slate-900 truncate">{{ $tab->customer_display_name }}</span>
                                            <span
                                                class="font-mono text-[11px] shrink-0 {{ $activeHeldTabId === $tab->id ? 'text-amber-950 font-black' : 'text-amber-800 font-bold' }}">
                                                ₹{{ number_format($tab->total_amount, 0) }}
                                            </span>
                                        </div>
                                        @if ($tab->table_identifier || $tab->accompanying_guest_name)
                                            <div class="flex items-center gap-1 mt-0.5 text-[10px] text-slate-500 truncate">
                                                @if ($tab->table_identifier)
                                                    <span
                                                        class="px-1 py-0.2 rounded font-mono shrink-0 {{ $activeHeldTabId === $tab->id ? 'bg-amber-600 text-white font-bold' : 'bg-slate-200 text-slate-700 font-semibold' }}">
                                                        {{ $tab->table_identifier }}
                                                    </span>
                                                @endif
                                                @if ($tab->accompanying_guest_name)
                                                    <span class="truncate text-amber-800">👤 {{ $tab->accompanying_guest_name }}</span>
                                                @endif
                                            </div>
                                        @endif
                                    </button>
                                    <button type="button" wire:click="printHeldTabTableCheck({{ $tab->id }})"
                                        class="px-1.5 flex items-center justify-center border-l text-[11px] transition-colors cursor-pointer shrink-0 {{ $activeHeldTabId === $tab->id ? 'border-amber-200 bg-indigo-50 hover:bg-indigo-100 text-indigo-900' : 'border-slate-200 bg-indigo-50/70 hover:bg-indigo-100 text-indigo-900' }}"
                                        title="Print Table Check for floor bearer to take to the table">
                                        <span>📄</span>
                                    </button>
                                </div>
                            @empty
                                <div class="py-4 px-2 text-center rounded-xl border border-dashed border-slate-200 bg-slate-50/50">
                                    <p class="text-[11px] text-slate-500">No tabs match &ldquo;{{ $heldTabSearch }}&rdquo;.</p>
                                </div>
                            @endforelse
                        </div>

                        <button type="button" wire:click="openHeldTabsListModal"
                            class="w-full py-1 px-2 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px] font-semibold border border-slate-200 transition-colors cursor-pointer flex items-center justify-center gap-1"
                            title="Manage all held tabs">
                            <span>☰ All ({{ $totalHeldTabsCount }})</span>
                        </button>
                    </div>
                </aside>
            @endif

            <!-- MAIN BILLING WORKSPACE (10 cols when Standard POS tabs rail visible, 12 cols otherwise) -->
            <div class="{{ (!$isBarTableGridMode && $totalHeldTabsCount > 0) ? 'lg:col-span-10' : 'lg:col-span-12' }} space-y-3">

                @if ($isBarTableGridMode)
                    <!-- Bar Table Order Header Bar -->
                    <div class="bg-amber-50/90 border border-amber-300 rounded-2xl px-3.5 py-2.5 shadow-2xs flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2.5">
                            <button type="button" id="bar-back-to-tables-btn" wire:click="returnToBarTableGrid"
                                class="px-3 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-amber-400 font-extrabold text-xs shadow-xs transition-all cursor-pointer flex items-center gap-1.5">
                                <span>← Back to Tables</span>
                            </button>
                            <span class="px-2.5 py-1 rounded-xl bg-amber-500 text-slate-950 font-black text-xs shadow-2xs">
                                🍸 {{ $tableNumber ?: 'Walk-Up Sale' }}
                            </span>
                            @if ($activeHeldTabId)
                                @php $curTabModel = $heldTabs->firstWhere('id', $activeHeldTabId); @endphp
                                @if ($curTabModel && ($curTabModel->ot_round_count ?? 0) > 0)
                                    <span class="px-2 py-0.5 rounded-md bg-emerald-100 text-emerald-800 border border-emerald-200 font-mono text-[11px] font-bold">
                                        OT Printed: Round #{{ $curTabModel->ot_round_count }}
                                    </span>
                                @endif
                            @endif
                        </div>

                        <div class="text-xs text-amber-950 font-semibold hidden sm:block">
                            Enter items, then tap <strong>Print OT &amp; Back</strong> to pin the order ticket on your desk.
                        </div>
                    </div>
                @endif

                <!-- 1. Customer Search + Side-by-Side Member / Room Guest / Saved Guest Details -->
                @if ($selectedRoomReservation || $selectedMember || $selectedGuest)
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-stretch">
                @endif

                <!-- Customer Search / Identification Card -->
                <div class="{{ ($selectedRoomReservation || $selectedMember || $selectedGuest) ? 'lg:col-span-5' : '' }} bg-white border border-slate-200 rounded-2xl p-3.5 shadow-2xs relative flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between mb-2">
                            <label for="customer-search-input"
                                class="text-[11px] font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                                <span class="inline-flex items-center justify-center w-4 h-4 rounded-full bg-amber-500 text-slate-950 font-black text-[10px]">1</span>
                                <span>Member / Guest / Room</span>
                                <kbd
                                    class="px-1.5 py-0.2 rounded bg-slate-100 text-amber-700 font-mono text-[10px] border border-slate-300 font-bold">F2</kbd>
                            </label>
                            <div class="flex items-center gap-2">
                                <x-webcam-qr-scanner
                                    wireMethod="scanCardToken"
                                    label="Webcam QR"
                                    buttonClass="px-2 py-0.5 rounded-lg bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/40 text-amber-900 text-[10px] font-extrabold cursor-pointer inline-flex items-center gap-1 transition"
                                />
                                @if ($selectedMember || $selectedRoomReservation || $selectedGuest)
                                    <button wire:click="resetMember" type="button"
                                        class="text-[11px] text-rose-600 hover:text-rose-800 font-semibold focus:outline-none cursor-pointer">
                                        Change [Del]
                                    </button>
                                @endif
                            </div>
                        </div>

                        <!-- Live Search Input -->
                        <div class="relative">
                            <input type="text" id="customer-search-input" x-ref="customerSearchInput"
                                wire:model.live.debounce.150ms="searchQuery"
                                @keydown.arrow-down.prevent.stop="navigateCustomers('down')"
                                @keydown.arrow-up.prevent.stop="navigateCustomers('up')"
                                @keydown.enter.prevent.stop="selectCustomer()"
                                placeholder="Scan card, member #, guest name, room # (101)..."
                                aria-label="Search members or room guests by card number, membership ID, room number, name, or phone"
                                class="w-full bg-slate-50 border border-slate-300 rounded-xl pl-9 pr-16 py-2.5 text-slate-900 placeholder-slate-400 font-mono text-xs sm:text-sm focus:bg-white focus:ring-2 focus:ring-amber-500 focus:border-amber-500 focus:outline-none">

                            <div class="absolute left-3 top-2.5 text-slate-400 pointer-events-none">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                </svg>
                            </div>

                            @if ($searchQuery)
                                <button type="button" wire:click="resetMember"
                                    class="absolute right-2 top-1.5 px-2 py-1 text-[11px] text-slate-500 hover:text-slate-800 rounded-lg bg-slate-100 cursor-pointer">
                                    Clear
                                </button>
                            @endif
                        </div>

                        <!-- Floating Customer Autocomplete Results Dropdown (Floats cleanly over Item Search below) -->
                        @if (!empty($customerSearchResults))
                            <div
                                class="absolute left-3.5 right-3.5 top-[78px] z-50 bg-white border border-slate-200 rounded-2xl shadow-2xl overflow-hidden divide-y divide-slate-100 max-h-80 overflow-y-auto">
                                @foreach ($customerSearchResults as $idx => $cMatch)
                                    @if (($cMatch['type'] ?? 'member') === 'room_guest')
                                        <div id="cust-result-{{ $idx }}" wire:click="selectRoomGuest({{ $cMatch['id'] }})"
                                            @mouseenter="highlightedCustIdx = {{ $idx }}"
                                            class="p-2.5 cursor-pointer flex items-center justify-between text-xs transition-colors"
                                            :class="highlightedCustIdx === {{ $idx }} ? 'bg-teal-50 text-teal-950 border-l-4 border-teal-500 font-medium' : 'text-slate-700 hover:bg-slate-50'">
                                            <div>
                                                <div class="font-bold text-slate-900 flex items-center gap-1.5">
                                                    <span class="text-teal-700 font-extrabold">🏨 {{ $cMatch['room_name'] }}</span>
                                                    <span
                                                        class="text-[10px] font-mono px-1.5 py-0.5 rounded bg-teal-100 text-teal-900 border border-teal-200 font-bold">{{ $cMatch['guest_name'] }}</span>
                                                </div>
                                                <div class="text-[10px] text-slate-500 mt-0.5">
                                                    Resident Guest • Sponsor: <strong
                                                        class="text-slate-700">{{ $cMatch['sponsor_name'] }}</strong> • {{ $cMatch['phone'] }}
                                                </div>
                                            </div>
                                            <div class="text-right shrink-0">
                                                <span
                                                    class="inline-block px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">Checked-In</span>
                                            </div>
                                        </div>
                                    @elseif (($cMatch['type'] ?? 'member') === 'guest')
                                        <div id="cust-result-{{ $idx }}" wire:click="selectSavedGuest({{ $cMatch['id'] }})"
                                            @mouseenter="highlightedCustIdx = {{ $idx }}"
                                            class="p-2.5 cursor-pointer flex items-center justify-between text-xs transition-colors"
                                            :class="highlightedCustIdx === {{ $idx }} ? 'bg-indigo-50 text-indigo-950 border-l-4 border-indigo-500 font-medium' : 'text-slate-700 hover:bg-slate-50'">
                                            <div class="min-w-0 pr-2">
                                                <div class="font-bold text-slate-900 flex items-center gap-1.5">
                                                    <span class="truncate">👤 {{ $cMatch['name'] }}</span>
                                                    <span
                                                        class="text-[10px] font-mono px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-900 border border-indigo-200 font-semibold shrink-0">Guest</span>
                                                </div>
                                                <div class="text-[10px] text-slate-500 mt-0.5 truncate">
                                                    Sponsor: <strong class="text-slate-700">{{ $cMatch['sponsor_name'] }}</strong> • {{ $cMatch['phone'] }}
                                                </div>
                                            </div>
                                            <div class="text-right shrink-0">
                                                <span class="block text-[10px] font-bold text-indigo-800">{{ $cMatch['category'] }}</span>
                                                <span class="block text-[9px] text-slate-400">{{ $cMatch['visit_date'] }}</span>
                                            </div>
                                        </div>
                                    @else
                                        <div id="cust-result-{{ $idx }}" wire:click="selectCustomerById({{ $cMatch['id'] }})"
                                            @mouseenter="highlightedCustIdx = {{ $idx }}"
                                            class="p-2.5 cursor-pointer flex items-center justify-between text-xs transition-colors"
                                            :class="highlightedCustIdx === {{ $idx }} ? 'bg-amber-50 text-amber-950 border-l-4 border-amber-500 font-medium' : 'text-slate-700 hover:bg-slate-50'">
                                            <div class="min-w-0 pr-2">
                                                <div class="font-bold text-slate-900 flex items-center gap-1.5">
                                                    <span class="truncate">{{ $cMatch['name'] }}</span>
                                                    <span
                                                        class="text-[10px] font-mono px-1.5 py-0.5 rounded bg-slate-100 text-amber-800 border border-slate-200 font-semibold shrink-0">{{ $cMatch['membership_number'] }}</span>
                                                </div>
                                                <div class="text-[10px] text-slate-500 mt-0.5 truncate">
                                                    Card: <span class="font-mono">{{ $cMatch['card_number'] }}</span> • {{ $cMatch['phone'] }}
                                                </div>
                                            </div>
                                            <div class="text-right shrink-0">
                                                <span
                                                    class="font-mono font-bold text-amber-700">₹{{ number_format($cMatch['balance_paise'] / 100, 2) }}</span>
                                                <span
                                                    class="block text-[9px] uppercase font-semibold text-slate-400">{{ $cMatch['category'] }}</span>
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                <!-- Side-by-Side Active Customer Details Card (Only visible once a Member or Room Guest is selected) -->
                @if ($selectedRoomReservation)
                    <div
                        class="lg:col-span-7 bg-white border border-teal-200 rounded-2xl p-3.5 shadow-2xs animate-fade-in ring-1 ring-teal-500/15 flex flex-col justify-between gap-2.5">
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex items-center space-x-2.5 min-w-0">
                                <div
                                    class="w-10 h-10 rounded-xl bg-gradient-to-tr from-teal-600 to-emerald-400 flex items-center justify-center font-bold text-white text-lg shadow-xs shrink-0">
                                    🏨
                                </div>
                                <div class="min-w-0">
                                    <h3 class="font-bold text-sm sm:text-base text-slate-900 tracking-tight truncate">
                                        {{ $selectedRoomReservation->guest?->name ?? $selectedRoomReservation->sponsorMember?->name ?? 'Resident Guest' }}
                                    </h3>
                                    <div class="flex items-center gap-1.5 mt-0.5 flex-wrap">
                                        <span
                                            class="text-[11px] font-mono font-bold text-teal-800 bg-teal-50 px-1.5 py-0.5 rounded border border-teal-200">{{ $selectedRoomReservation->facility->name }}</span>
                                        <span class="text-[11px] font-mono text-slate-500">{{ $selectedRoomReservation->reservation_number }}</span>
                                    </div>
                                </div>
                            </div>

                            <span
                                class="text-[11px] px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200 font-semibold capitalize shrink-0 inline-flex items-center gap-1">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                                Checked-In
                            </span>
                        </div>

                        <div class="px-3 py-2 rounded-xl bg-teal-50/70 border border-teal-200/80 text-xs flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span class="text-slate-600">Stay: <strong class="font-mono text-slate-800">{{ $selectedRoomReservation->check_in_date->format('d M') }} &rarr; {{ $selectedRoomReservation->check_out_date->format('d M Y') }}</strong></span>
                                <span class="text-slate-600">Sponsor: <strong class="text-slate-900">{{ $selectedRoomReservation->sponsorMember ? ($selectedRoomReservation->sponsorMember->name . ' (' . $selectedRoomReservation->sponsorMember->membership_number . ')') : 'Direct Booking' }}</strong></span>
                            </div>
                            @if ($selectedRoomReservation->sponsorMember && $memberWalletBalancePaise > 0)
                                <span class="px-2 py-0.5 rounded-lg bg-white border border-teal-200/70 font-mono font-extrabold text-amber-950 text-xs">
                                    💳 Sponsor: ₹{{ number_format($memberWalletBalancePaise / 100, 2) }}
                                </span>
                            @endif
                        </div>
                    </div>
                @elseif ($selectedMember)
                    <div class="lg:col-span-7 bg-white border border-slate-200 rounded-2xl p-3.5 shadow-2xs animate-fade-in flex flex-col justify-between gap-2.5">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="flex items-center space-x-2.5 min-w-0">
                                @php
                                    $posInitials = strtoupper(substr($selectedMember->person->first_name ?? 'M', 0, 1) . substr($selectedMember->person->last_name ?? '', 0, 1));
                                @endphp
                                @if ($selectedMember->photo_url)
                                    <a href="{{ $selectedMember->photo_url }}" target="_blank" title="View full member photo" class="shrink-0">
                                        <img src="{{ $selectedMember->photo_url }}" alt="{{ $selectedMember->name }}"
                                            class="w-10 h-10 rounded-xl object-cover border border-slate-200 shadow-xs"
                                            onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                        <div style="display: none;"
                                            class="w-10 h-10 rounded-xl bg-gradient-to-tr from-amber-500 to-yellow-400 items-center justify-center font-bold text-slate-950 text-sm shadow-xs">
                                            {{ $posInitials }}
                                        </div>
                                    </a>
                                @else
                                    <div
                                        class="w-10 h-10 rounded-xl bg-gradient-to-tr from-amber-500 to-yellow-400 flex items-center justify-center font-bold text-slate-950 text-sm shadow-xs shrink-0">
                                        {{ $posInitials }}
                                    </div>
                                @endif
                                <div class="min-w-0">
                                    <div class="flex items-center gap-1.5 flex-wrap">
                                        <h3 class="font-bold text-sm sm:text-base text-slate-900 tracking-tight truncate">
                                            {{ $selectedMember->person->first_name }} {{ $selectedMember->person->last_name }}
                                        </h3>
                                        <span
                                            class="text-[10px] px-1.5 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200 font-semibold capitalize shrink-0">
                                            {{ $selectedMember->status->value }}
                                        </span>
                                    </div>
                                    <div class="flex items-center gap-1.5 mt-0.5 flex-wrap text-[11px]">
                                        <span
                                            class="font-mono font-semibold text-amber-800 bg-amber-50 px-1.5 py-0.2 rounded border border-amber-200">{{ $selectedMember->membership_number }}</span>
                                        <span class="text-slate-500 truncate">{{ $selectedMember->category->name }}</span>
                                        <span class="text-slate-400">•</span>
                                        <span class="font-mono text-slate-500">Card: <strong class="text-slate-700">{{ $activeCard ? $activeCard->card_number : 'None' }}</strong></span>
                                    </div>
                                </div>
                            </div>

                            <!-- Compact Prepaid Wallet Box + Top Up Trigger -->
                            <div class="flex items-center gap-2.5 px-3 py-2 rounded-xl bg-gradient-to-br from-amber-50 via-amber-100/40 to-orange-50 border border-amber-300/80 shrink-0">
                                <div>
                                    <div class="text-[9px] font-bold uppercase tracking-wider text-amber-900 flex items-center gap-1">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                                        <span>Prepaid Wallet</span>
                                    </div>
                                    <div class="text-lg sm:text-xl font-black font-mono text-amber-950 tracking-tight leading-tight">
                                        ₹{{ number_format($memberWalletBalancePaise / 100, 2) }}
                                    </div>
                                </div>

                                @if ($this->canRechargeWallet())
                                    <button type="button" wire:click="openRechargeModal"
                                        class="px-2.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white font-bold text-xs shadow-xs transition-all active:scale-95 cursor-pointer flex items-center gap-1 shrink-0"
                                        title="Add prepaid funds to this member's wallet">
                                        <span>⚡</span>
                                        <span>Top Up Wallet</span>
                                    </button>
                                @endif
                            </div>
                        </div>

                        <!-- Collapsible Dependents (on-demand disclosure) -->
                        @if ($selectedMember->dependents->isNotEmpty())
                            <details class="pt-1.5 border-t border-slate-100 group">
                                <summary class="text-[11px] font-bold uppercase tracking-wider text-slate-600 cursor-pointer flex items-center justify-between select-none list-none hover:text-amber-700">
                                    <span>Registered Dependents ({{ $selectedMember->dependents->count() }})</span>
                                    <span class="text-[10px] font-semibold text-slate-400 group-open:hidden">Show ▾</span>
                                    <span class="text-[10px] font-semibold text-amber-700 hidden group-open:inline">Hide ▴</span>
                                </summary>
                                <div class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                                    @foreach ($selectedMember->dependents as $dep)
                                        <div
                                            class="flex items-center justify-between gap-2 text-xs px-2 py-1 rounded-lg bg-slate-50 border border-slate-200">
                                            <div class="flex items-center gap-2 min-w-0">
                                                @if ($dep->photo_url)
                                                    <a href="{{ $dep->photo_url }}" target="_blank" title="View dependent photo" class="shrink-0">
                                                        <img src="{{ $dep->photo_url }}" alt="{{ $dep->person?->full_name ?? 'Dependent' }}"
                                                            class="w-5 h-5 rounded object-cover border border-slate-200 shrink-0"
                                                            onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                                        <span style="display: none;" class="w-5 h-5 rounded bg-amber-100 text-amber-800 font-bold text-[10px] items-center justify-center shrink-0">
                                                            {{ strtoupper(substr($dep->person->first_name ?? 'D', 0, 1)) }}
                                                        </span>
                                                    </a>
                                                @else
                                                    <span class="w-5 h-5 rounded bg-amber-100 text-amber-800 font-bold text-[10px] flex items-center justify-center shrink-0">
                                                        {{ strtoupper(substr($dep->person->first_name ?? 'D', 0, 1)) }}
                                                    </span>
                                                @endif
                                                <span class="text-slate-700 truncate">{{ $dep->person->first_name }} {{ $dep->person->last_name }}
                                                    ({{ $dep->relationship }})</span>
                                            </div>
                                            <span
                                                class="text-[10px] px-1.5 py-0.5 rounded shrink-0 {{ $dep->can_spend_wallet ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-slate-100 text-slate-500' }}">
                                                {{ $dep->can_spend_wallet ? 'Wallet OK' : 'No Wallet' }}
                                            </span>
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        @endif
                    </div>
                @elseif ($selectedGuest)
                    <div class="lg:col-span-7 bg-white border border-indigo-200 rounded-2xl p-3.5 shadow-2xs animate-fade-in ring-1 ring-indigo-500/15 flex flex-col justify-between gap-2.5">
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex items-center space-x-2.5 min-w-0">
                                <div
                                    class="w-10 h-10 rounded-xl bg-gradient-to-tr from-indigo-600 to-violet-500 flex items-center justify-center font-bold text-white text-lg shadow-xs shrink-0">
                                    👤
                                </div>
                                <div class="min-w-0">
                                    <h3 class="font-bold text-sm sm:text-base text-slate-900 tracking-tight truncate">
                                        {{ $selectedGuest->name }}
                                    </h3>
                                    <div class="flex items-center gap-1.5 mt-0.5 flex-wrap text-[11px]">
                                        <span
                                            class="font-mono font-bold text-indigo-800 bg-indigo-50 px-1.5 py-0.2 rounded border border-indigo-200">Saved Guest</span>
                                        <span class="text-slate-500 font-mono">{{ $selectedGuest->phone ?? 'No Phone' }}</span>
                                    </div>
                                </div>
                            </div>

                            <span
                                class="text-[11px] px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-800 border border-indigo-200 font-semibold capitalize shrink-0">
                                {{ $selectedGuest->status ?? 'registered' }}
                            </span>
                        </div>

                        <div class="px-3 py-2 rounded-xl bg-indigo-50/70 border border-indigo-200/80 text-xs flex flex-wrap items-center justify-between gap-2">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span class="text-slate-600">Visit Date: <strong class="font-mono text-slate-800">{{ $selectedGuest->visit_date?->format('d M Y') ?? '—' }}</strong></span>
                                <span class="text-slate-600">Sponsor: <strong class="text-slate-900">{{ $selectedGuest->sponsor instanceof \App\Domain\Membership\Models\Member ? ($selectedGuest->sponsor->name . ' (' . $selectedGuest->sponsor->membership_number . ')') : ($selectedGuest->sponsor?->name ?? 'Sponsor Linked') }}</strong></span>
                            </div>
                            <span class="text-[10px] font-bold text-indigo-900">
                                Cash or UPI settlement (Zero-Credit)
                            </span>
                        </div>
                    </div>
                @endif

                @if ($selectedRoomReservation || $selectedMember || $selectedGuest)
                    </div>
                @endif

                <!-- 2. Item Search + Optional Quick-Pick Bar (Directly below Member card) -->
                <div class="bg-white border border-slate-200 rounded-2xl p-3.5 shadow-2xs relative space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <label for="item-search-input"
                            class="text-[11px] font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                            <span class="inline-flex items-center justify-center w-4 h-4 rounded-full bg-amber-500 text-slate-950 font-black text-[10px]">2</span>
                            <span>Add Items (Name, Code, or Barcode)</span>
                            <kbd
                                class="px-1.5 py-0.2 rounded bg-slate-100 text-amber-700 font-mono text-[10px] border border-slate-300 font-bold">F3</kbd>
                        </label>
                        <span class="text-[11px] text-slate-400 hidden sm:inline">↑↓ navigate • Enter adds</span>
                    </div>

                    <div class="relative">
                        <input type="text" id="item-search-input" x-ref="itemSearchInput"
                            wire:model.live.debounce.150ms="itemSearch"
                            @keydown.arrow-down.prevent.stop="navigateItems('down')"
                            @keydown.arrow-up.prevent.stop="navigateItems('up')" @keydown.enter.prevent.stop="selectItem()"
                            @keydown="if (getProp('showServingModal')) {
                                        if (['1', '2', '3'].includes($event.key)) {
                                            $event.preventDefault();
                                            selectServingByIndex(parseInt($event.key) - 1);
                                        } else if ($event.key === 'Escape') {
                                            $event.preventDefault();
                                            $wire.closeServingModal();
                                        }
                                    }" placeholder="Type item name, code or barcode (e.g. Beer, Meals, 890123400001)..."
                            aria-label="Search saleable items by name, item code and barcode"
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl pl-9 pr-16 py-2.5 text-slate-900 placeholder-slate-400 font-mono text-xs sm:text-sm focus:bg-white focus:ring-2 focus:ring-amber-500 focus:border-amber-500 focus:outline-none">

                        <div class="absolute left-3 top-2.5 text-slate-400 pointer-events-none">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                            </svg>
                        </div>

                        @if ($itemSearch)
                            <button type="button" wire:click="$set('itemSearch', ''); $set('itemSearchResults', []);"
                                class="absolute right-2 top-1.5 px-2 py-1 text-[11px] text-slate-500 hover:text-slate-800 rounded-lg bg-slate-100 cursor-pointer">
                                Clear
                            </button>
                        @endif
                    </div>

                    <!-- Optional 1-Tap Quick-Pick Strip (Hidden by default via System Settings) -->
                    @if ($showQuickPickItems && $quickPickTariffs->isNotEmpty())
                        <div class="flex items-center gap-1.5 overflow-x-auto pb-0.5">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 shrink-0 mr-0.5">Quick:</span>
                            @foreach ($quickPickTariffs as $qTariff)
                                <button type="button" wire:click="addToCart({{ $qTariff->id }})"
                                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-slate-50 hover:bg-amber-50 text-slate-700 hover:text-amber-950 border border-slate-200 hover:border-amber-300 text-[11px] font-semibold transition-colors cursor-pointer shrink-0">
                                    <span class="truncate max-w-[115px]">{{ $qTariff->name }}</span>
                                    <span class="font-mono text-[10px] font-bold text-amber-800">₹{{ number_format($qTariff->rate_paise / 100, 0) }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <!-- Floating Item Search Autocomplete Results -->
                    @if (!empty($itemSearchResults))
                        <div
                            class="absolute left-3.5 right-3.5 top-[78px] z-50 bg-white border border-slate-200 rounded-2xl shadow-2xl overflow-hidden divide-y divide-slate-100 max-h-80 overflow-y-auto">
                            @foreach ($itemSearchResults as $idx => $itemMatch)
                                <div id="item-result-{{ $idx }}"
                                    wire:click="{{ $itemMatch['has_multiple_servings'] ? 'openServingModalForItem(' . json_encode($itemMatch) . ')' : 'addToCart(' . $itemMatch['tariff_id'] . ')' }}"
                                    @click="const inp = document.getElementById('item-search-input'); if (inp) { inp.value = ''; inp.focus(); }"
                                    @mouseenter="highlightedItemIdx = {{ $idx }}"
                                    class="p-3 cursor-pointer flex items-center justify-between text-xs transition-colors"
                                    :class="highlightedItemIdx === {{ $idx }} ? 'bg-amber-50 text-amber-950 border-l-4 border-amber-500 font-medium' : 'text-slate-700 hover:bg-slate-50'">
                                    <div class="flex-1 min-w-0 pr-4">
                                        <div class="font-bold flex items-center gap-2 truncate">
                                            <span class="text-sm text-slate-900">{{ $itemMatch['name'] }}</span>
                                            <span
                                                class="text-[10px] font-mono px-1.5 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 uppercase font-semibold">{{ $itemMatch['code'] }}</span>
                                            @if ($itemMatch['barcode'])
                                                <span
                                                    class="text-[10px] font-mono px-1.5 py-0.5 rounded bg-slate-100 text-slate-500 border border-slate-200">🏷
                                                    {{ $itemMatch['barcode'] }}</span>
                                            @endif
                                        </div>
                                        <div class="text-[11px] text-slate-500 mt-1 flex items-center gap-2 flex-wrap">
                                            <span
                                                class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-semibold {{ $itemMatch['has_multiple_servings'] ? 'bg-amber-50 text-amber-800 border border-amber-200' : 'bg-slate-100 text-slate-700' }}">
                                                {{ $itemMatch['serving_display'] }}
                                            </span>
                                            @if (!empty($itemMatch['promo_badge']))
                                                <span
                                                    class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                    🎁 {{ $itemMatch['promo_badge'] }}
                                                </span>
                                            @endif
                                            <span
                                                class="{{ !$itemMatch['is_in_stock'] ? 'text-rose-600 font-bold' : (($itemMatch['stock_qty'] !== null && (float) $itemMatch['stock_qty'] <= 0) ? 'text-amber-700 font-semibold' : 'text-emerald-700') }}">
                                                @if ($itemMatch['stock_qty'] !== null)
                                                    ●
                                                    @if ($itemMatch['is_in_stock'])
                                                        Stock: {{ $itemMatch['stock_qty'] }} {{ $itemMatch['base_unit'] }}@if ((float) $itemMatch['stock_qty'] <= 0) (Negative Allowed)@endif
                                                    @else
                                                        OUT OF STOCK
                                                    @endif
                                                @else
                                                    ● Available
                                                @endif
                                            </span>
                                        </div>
                                    </div>

                                    <div class="text-right">
                                        <div class="font-bold font-mono text-sm text-amber-700">
                                            {{ $itemMatch['rate_display'] }}
                                        </div>
                                        <span class="inline-block mt-1 text-[11px] font-semibold text-slate-500">
                                            {{ $itemMatch['has_multiple_servings'] ? 'Select Unit ↵' : '+ Add to bill ↵' }}
                                        </span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                <!-- 3. Guest Registration & Current Order Section (Hidden until an item is added or a tab is active) -->
                @if (!empty($cart) || $activeHeldTabId)
                    @if ($isGuestSale)
                        <div class="bg-amber-50/80 border border-amber-300 rounded-2xl p-3.5 shadow-2xs animate-fade-in space-y-2.5">
                            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] font-bold uppercase tracking-wider text-amber-900">
                                <span>👤 Guest Pass Registration</span>
                                <span class="text-[11px] font-normal normal-case text-slate-600">
                                    Sponsor: <strong class="text-slate-900">{{ $selectedMember ? ($selectedMember->person->first_name . ' ' . $selectedMember->person->last_name . ' (' . $selectedMember->membership_number . ')') : 'Select a member above!' }}</strong>
                                </span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                <div>
                                    <label class="block text-[11px] text-slate-700 font-semibold mb-0.5">Guest First Name *</label>
                                    <input type="text" wire:model="guestFirstName" placeholder="e.g. Rahul"
                                        class="w-full bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 text-xs text-slate-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                </div>
                                <div>
                                    <label class="block text-[11px] text-slate-700 font-semibold mb-0.5">Guest Last Name</label>
                                    <input type="text" wire:model="guestLastName" placeholder="e.g. Varma"
                                        class="w-full bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 text-xs text-slate-900 focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                </div>
                                <div>
                                    <label class="block text-[11px] text-slate-700 font-semibold mb-0.5">Mobile Phone</label>
                                    <input type="text" wire:model="guestPhone" placeholder="98XXXXXXXX"
                                        class="w-full bg-white border border-slate-300 rounded-lg px-2.5 py-1.5 text-xs text-slate-900 font-mono focus:ring-2 focus:ring-amber-500 focus:outline-none">
                                </div>
                            </div>
                        </div>
                    @endif

                    <!-- Active Cart & Checkout Panel -->
                    <div class="bg-white border border-slate-200 rounded-2xl p-4 shadow-2xs space-y-3 animate-fade-in">
                        <!-- Order Header Toolbar: Title, Count, Hold Tab, Walk-Out, Clear -->
                        <div class="flex flex-wrap items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
                            <div class="flex items-center gap-2">
                                <span class="text-sm font-extrabold text-slate-900 tracking-tight flex items-center gap-1.5 whitespace-nowrap">
                                    <span>🧾</span>
                                    <span>Current Order</span>
                                </span>
                                <span
                                    class="text-[11px] px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200/80 font-mono font-bold whitespace-nowrap">
                                    {{ count($cart) }} {{ count($cart) === 1 ? 'item' : 'items' }}
                                </span>
                            </div>
                            <div class="flex items-center flex-wrap gap-1.5">
                                @if (!empty($cart))
                                    <button type="button" wire:click="openHoldTabModal"
                                        class="text-[11px] px-2.5 py-1 rounded-lg bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold shadow-2xs transition-all cursor-pointer inline-flex items-center gap-1"
                                        title="Hold current order as a running bar/table tab (F6)">
                                        <span>🍸 Hold Tab</span>
                                        <kbd class="px-1 py-0.2 rounded bg-white/75 text-slate-950 font-mono text-[9px] font-bold border border-amber-600/40">F6</kbd>
                                    </button>
                                @endif
                                @if (count($cart) > 0 && ($selectedMember || $selectedRoomReservation || $selectedGuest))
                                    <button wire:click="openUnsettledWalkoutModal" type="button"
                                        class="text-[11px] text-rose-700 hover:text-rose-900 hover:bg-rose-50 px-2.5 py-1 rounded-lg border border-rose-200/90 font-semibold transition-all focus:outline-none cursor-pointer inline-flex items-center gap-1"
                                        title="Record order as an unsettled walk-out if member left without paying">
                                        <span>🚶 Walk-Out Dues</span>
                                    </button>
                                @endif
                                @if (count($cart) > 0)
                                    <button wire:click="clearCart" type="button"
                                        class="text-[11px] text-slate-500 hover:text-rose-600 hover:bg-rose-50 px-2 py-1 rounded-lg border border-slate-200 hover:border-rose-200 font-semibold transition-all focus:outline-none cursor-pointer inline-flex items-center gap-1">
                                        <span>Clear</span>
                                        <kbd class="px-1 text-[9px] font-mono bg-slate-100 border border-slate-200 rounded text-slate-500">Esc</kbd>
                                    </button>
                                @endif
                            </div>
                        </div>

                        <!-- Compact 1-Line Service Metadata Strip (Bearer | Table | Accompanying Guest) -->
                        <div class="p-2 rounded-xl bg-slate-50 border border-slate-200 grid grid-cols-1 sm:grid-cols-3 gap-2 text-xs">
                            <div class="flex items-center gap-1.5 min-w-0">
                                <label for="pos-waiter-select" class="text-[10px] font-bold uppercase text-slate-500 shrink-0">
                                    Bearer:
                                </label>
                                <select id="pos-waiter-select" wire:model.live="selectedWaiterId"
                                    class="w-full min-w-0 py-1 px-2 text-xs rounded-lg bg-white border border-slate-300 text-slate-900 font-medium focus:outline-none focus:ring-1 focus:ring-amber-500">
                                    <option value="">Direct Counter</option>
                                    @foreach ($this->waiters as $w)
                                        <option value="{{ $w->id }}">{{ $w->code }} • {{ $w->name }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="flex items-center gap-1.5 min-w-0">
                                <label for="pos-table-input" class="text-[10px] font-bold uppercase text-slate-500 shrink-0">
                                    Table:
                                </label>
                                <input type="text" id="pos-table-input" wire:model.live.debounce.300ms="tableNumber" placeholder="Table 4 / Bar"
                                    class="w-full min-w-0 py-1 px-2 text-xs rounded-lg bg-white border border-slate-300 text-slate-900 font-medium focus:outline-none focus:ring-1 focus:ring-amber-500">
                            </div>

                            <div class="flex items-center gap-1.5 min-w-0">
                                <label for="pos-guest-input" class="text-[10px] font-bold uppercase text-slate-500 shrink-0">
                                    Guest:
                                </label>
                                <input type="text" id="pos-guest-input" wire:model.live.debounce.300ms="accompanyingGuestName" placeholder="Optional name"
                                    class="w-full min-w-0 py-1 px-2 text-xs rounded-lg bg-white border border-slate-300 text-slate-900 font-medium focus:outline-none focus:ring-1 focus:ring-amber-500">
                            </div>
                        </div>

                        @if ($activeHeldTabId)
                            <div
                                class="px-3 py-2 rounded-xl bg-amber-50 border border-amber-300 text-slate-900 flex flex-wrap items-center justify-between gap-2 animate-fade-in">
                                <div class="flex items-center gap-2 text-xs">
                                    <span class="text-sm">🍸</span>
                                    <span class="font-black uppercase tracking-wide text-amber-950">Active Bar Tab</span>
                                    @if ($tabTableIdentifier)
                                        <span class="px-1.5 py-0.2 rounded bg-amber-200 text-amber-900 font-mono text-[10px] font-bold">
                                            {{ $tabTableIdentifier }}
                                        </span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <button type="button" wire:click="resetWorkspaceToNewBill"
                                        class="px-2 py-1 rounded-lg bg-white text-slate-700 hover:bg-slate-100 text-[11px] font-bold border border-slate-300 cursor-pointer">
                                        ＋ Park &amp; New
                                    </button>
                                    <button type="button" wire:click="voidActiveHeldTab('Voided by cashier')"
                                        wire:confirm="Are you sure you want to void this open tab?"
                                        class="px-2 py-1 rounded-lg text-rose-600 hover:bg-rose-50 text-[11px] font-semibold cursor-pointer">
                                        Void Tab
                                    </button>
                                </div>
                            </div>
                        @endif

                        @if (empty($cart))
                            <div class="py-4 px-3 text-center rounded-xl border border-dashed border-slate-200 bg-slate-50/50 text-xs text-slate-500">
                                Tab cart is empty — add items above or click <strong>Void Tab</strong> to close it.
                            </div>
                        @else
                            <!-- Scrollable Order Table -->
                            <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
                                <div class="max-h-[30vh] overflow-y-auto">
                                <table class="w-full text-left text-xs">
                                    <thead
                                        class="bg-slate-50 sticky top-0 z-10 border-b border-slate-200 text-[10px] uppercase font-bold text-slate-600">
                                        <tr>
                                            <th class="py-2 pl-3 pr-1.5 w-8 text-center">#</th>
                                            <th class="py-2 px-2.5">Item</th>
                                            <th class="py-2 px-2.5 text-right">Rate &amp; GST</th>
                                            <th class="py-2 px-2 text-center w-32">Qty</th>
                                            <th class="py-2 px-2.5 text-right">Total</th>
                                            <th class="py-2 pl-1.5 pr-3 text-center w-10"></th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 text-slate-800">
                                        @foreach ($cart as $index => $item)
                                            @php
                                                $lineGrossPaise = (int) ($item['gross_amount_paise'] ?? round($item['quantity'] * $item['unit_price_paise']));
                                                $lineDiscountPaise = (int) ($item['discount_amount_paise'] ?? 0);
                                                $lineTaxPaise = (int) ($item['tax_amount_paise'] ?? round((max(0, $lineGrossPaise - $lineDiscountPaise) * $item['tax_percent']) / 100));
                                                $lineNetPaise = (int) ($item['line_total_paise'] ?? (max(0, $lineGrossPaise - $lineDiscountPaise) + $lineTaxPaise));
                                                $freeQty = (float) ($item['free_quantity'] ?? 0);
                                                $ctaAddQty = (int) ($item['promo_cta_add_qty'] ?? 0);
                                            @endphp
                                            <tr class="hover:bg-slate-50/80 transition-colors">
                                                <td class="py-2 pl-3 pr-1.5 text-center font-mono text-[11px] text-slate-400">
                                                    {{ $index + 1 }}
                                                </td>
                                                <td class="py-2 px-2.5">
                                                    <div class="font-bold text-slate-900 text-xs sm:text-sm flex items-center gap-1.5 flex-wrap">
                                                        <span>{{ $item['name'] }}</span>
                                                        @if (!empty($item['serving_name']))
                                                            <span
                                                                class="text-[10px] font-mono px-1.5 py-0.2 rounded bg-amber-50 text-amber-800 border border-amber-200 font-semibold">
                                                                {{ $item['serving_name'] }}
                                                            </span>
                                                        @endif
                                                        @if ($freeQty > 0 && !empty($item['promotion_badge']))
                                                            <span
                                                                class="text-[10px] px-1.5 py-0.2 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 font-bold">
                                                                🎁 {{ $item['promotion_badge'] }} •
                                                                {{ rtrim(rtrim(number_format($freeQty, 2, '.', ''), '0'), '.') }} Free
                                                            </span>
                                                        @elseif ($ctaAddQty > 0)
                                                            <button type="button" wire:click="claimPromoFreeItem({{ $index }})"
                                                                class="text-[10px] px-1.5 py-0.2 rounded bg-emerald-600 hover:bg-emerald-700 text-white font-bold transition-colors cursor-pointer">
                                                                +{{ $ctaAddQty }} Free Offer Available
                                                            </button>
                                                        @elseif (!empty($item['promo_pending_member_label']))
                                                            <span
                                                                class="text-[10px] px-1.5 py-0.2 rounded bg-sky-50 text-sky-700 border border-sky-200 font-semibold">
                                                                {{ $item['promo_pending_member_label'] }}
                                                            </span>
                                                        @endif
                                                    </div>
                                                    @if ($lineDiscountPaise > 0)
                                                        <div class="text-[10px] text-emerald-700 font-semibold font-mono">
                                                            Saved ₹{{ number_format($lineDiscountPaise / 100, 2) }}
                                                        </div>
                                                    @endif
                                                </td>
                                                <td class="py-2 px-2.5 text-right font-mono text-[11px] text-slate-600">
                                                    <div>₹{{ number_format($item['unit_price_paise'] / 100, 2) }}</div>
                                                    <div class="text-[10px] text-slate-400">+{{ $item['tax_percent'] }}%</div>
                                                </td>
                                                <td class="py-2 px-2 text-center">
                                                    <div class="inline-flex items-center space-x-1">
                                                        <button type="button" wire:click="updateQuantity({{ $index }}, -1)"
                                                            class="w-6 h-6 rounded-md bg-slate-100 text-slate-700 hover:bg-slate-200 flex items-center justify-center font-bold text-xs focus:outline-none focus:ring-2 focus:ring-amber-400 cursor-pointer"
                                                            aria-label="Decrease quantity">-</button>

                                                        <input type="number" min="1" step="1" value="{{ $item['quantity'] }}"
                                                            wire:change="setCartQuantity({{ $index }}, $event.target.value)"
                                                            wire:keydown.enter.prevent="$wire.setCartQuantity({{ $index }}, $event.target.value); $dispatch('focus-item-search');"
                                                            @keydown.arrow-down.prevent="
                                                                const inputs = Array.from(document.querySelectorAll('.cart-qty-input'));
                                                                const idx = inputs.indexOf($el);
                                                                if (idx !== -1 && idx < inputs.length - 1) { inputs[idx + 1].focus(); inputs[idx + 1].select(); }
                                                            " @keydown.arrow-up.prevent="
                                                                const inputs = Array.from(document.querySelectorAll('.cart-qty-input'));
                                                                const idx = inputs.indexOf($el);
                                                                if (idx > 0) { inputs[idx - 1].focus(); inputs[idx - 1].select(); }
                                                            "
                                                            class="cart-qty-input w-11 text-center bg-slate-50 border border-slate-300 rounded-md py-0.5 font-mono text-slate-900 text-xs font-bold focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none"
                                                            aria-label="Item quantity for {{ $item['name'] }}">

                                                        <button type="button" wire:click="updateQuantity({{ $index }}, 1)"
                                                            class="w-6 h-6 rounded-md bg-slate-100 text-slate-700 hover:bg-slate-200 flex items-center justify-center font-bold text-xs focus:outline-none focus:ring-2 focus:ring-amber-400 cursor-pointer"
                                                            aria-label="Increase quantity">+</button>
                                                    </div>
                                                </td>
                                                <td class="py-2 px-2.5 text-right font-mono font-bold text-slate-900 text-xs sm:text-sm">
                                                    @if ($lineDiscountPaise > 0)
                                                        <div class="text-[10px] text-slate-400 line-through font-normal">
                                                            ₹{{ number_format(($lineGrossPaise + (int) round(($lineGrossPaise * $item['tax_percent']) / 100)) / 100, 2) }}
                                                        </div>
                                                    @endif
                                                    <div>₹{{ number_format($lineNetPaise / 100, 2) }}</div>
                                                </td>
                                                <td class="py-2 pl-1.5 pr-3 text-center">
                                                    <button type="button" wire:click="removeFromCart({{ $index }})"
                                                        class="p-1 rounded-md text-rose-500 hover:text-rose-700 hover:bg-rose-50 transition-colors focus:outline-none cursor-pointer"
                                                        title="Remove item [Del]" aria-label="Remove item">
                                                        <svg class="w-4 h-4 mx-auto" fill="none" stroke="currentColor"
                                                            viewBox="0 0 24 24">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                        </svg>
                                                    </button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Compact Totals Summary + 3 Payment Action Buttons (Step 3: Collect Payment) -->
                        <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 flex flex-wrap items-center justify-between gap-3 text-xs">
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-slate-600">
                                <span>Subtotal: <strong class="font-mono text-slate-900">₹{{ number_format($cartGross, 2) }}</strong></span>
                                @if ($cartDiscount > 0)
                                    <span class="text-emerald-700 font-semibold">Promotional Discount: <strong class="font-mono">-₹{{ number_format($cartDiscount, 2) }}</strong></span>
                                @endif
                                <span>GST: <strong class="font-mono text-slate-900">₹{{ number_format($cartTax, 2) }}</strong></span>
                            </div>
                            <div class="flex items-baseline gap-2">
                                <span class="text-xs font-bold uppercase tracking-wider text-slate-700">Net Payable:</span>
                                <span class="text-2xl font-black font-mono text-amber-700">₹{{ number_format($cartNet, 2) }}</span>
                            </div>
                        </div>

                        <div>
                            <div class="text-[11px] font-bold uppercase tracking-wider text-slate-600 mb-2 flex items-center justify-between">
                                <span class="flex items-center gap-1.5">
                                    <span class="inline-flex items-center justify-center w-4 h-4 rounded-full bg-amber-500 text-slate-950 font-black text-[10px]">3</span>
                                    <span>Order Actions (No Credit)</span>
                                </span>
                                <span class="text-[11px] text-amber-700 font-bold">
                                    {{ $isBarTableGridMode ? 'F6 Print OT • F7 Table Check • F8 Settle Bill' : 'F7 Table Check • F8 Settle Bill' }}
                                </span>
                            </div>
                            <div class="grid grid-cols-1 {{ $isBarTableGridMode ? 'sm:grid-cols-3' : 'sm:grid-cols-2' }} gap-3">
                                @php
                                    $hasSelectedCustomer = (bool) ($selectedMember || $selectedRoomReservation || $selectedGuest);
                                @endphp

                                @if ($isBarTableGridMode)
                                    <!-- Bar Mode Primary Option: Print OT & Return to Table Grid [F6] -->
                                    <button type="button" id="bar-print-ot-btn" wire:click="printOrderTicketAndParkTab" wire:loading.attr="disabled" @if (!$hasSelectedCustomer) disabled @endif
                                        class="p-3.5 rounded-xl border text-left flex flex-col justify-between transition-all focus:outline-none focus:ring-2 focus:ring-amber-400 {{ $hasSelectedCustomer ? 'bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 border-amber-500 text-slate-950 cursor-pointer active:scale-95 shadow-sm' : 'bg-slate-100 border-slate-200 text-slate-400 cursor-not-allowed opacity-60' }}"
                                        title="Print unified Order Ticket (OT) slip, save table tab, and return to Tables Grid (F6)">
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="font-extrabold text-sm flex items-center gap-1.5">
                                                <span>🧾</span>
                                                <span>Print OT &amp; Back</span>
                                            </span>
                                            <kbd
                                                class="px-1.5 py-0.5 rounded font-bold text-[10px] border {{ $hasSelectedCustomer ? 'bg-white/80 text-slate-950 border-amber-600/40' : 'bg-slate-200 text-slate-500 border-slate-300' }}">F6</kbd>
                                        </div>
                                        <div class="mt-1.5 flex items-center justify-between text-xs">
                                            <span class="{{ $hasSelectedCustomer ? 'text-slate-900 font-semibold' : 'text-slate-400' }}">Desk Order Ticket</span>
                                            <span class="font-bold font-mono">{{ $hasSelectedCustomer ? ($tableNumber ?: 'Save Tab') : 'Select Member' }}</span>
                                        </div>
                                    </button>
                                @endif

                                <!-- Primary Option: Table Check [F7] -->
                                <button type="button" wire:click="printCurrentCartTableCheck" wire:loading.attr="disabled" @if (!$hasSelectedCustomer) disabled @endif
                                    class="p-3.5 rounded-xl border text-left flex flex-col justify-between transition-all focus:outline-none focus:ring-2 focus:ring-indigo-400 {{ $hasSelectedCustomer ? 'bg-indigo-600 hover:bg-indigo-500 border-indigo-600 text-white cursor-pointer active:scale-95 shadow-sm' : 'bg-slate-100 border-slate-200 text-slate-400 cursor-not-allowed opacity-60' }}"
                                    title="Print interim Table Check for bearer to present at table (F7)">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-extrabold text-sm flex items-center gap-1.5">
                                            <span>📄</span>
                                            <span>Table Check</span>
                                        </span>
                                        <kbd
                                            class="px-1.5 py-0.5 rounded font-bold text-[10px] border {{ $hasSelectedCustomer ? 'bg-indigo-700 text-white border-indigo-500' : 'bg-slate-200 text-slate-500 border-slate-300' }}">F7</kbd>
                                    </div>
                                    <div class="mt-1.5 flex items-center justify-between text-xs">
                                        <span class="{{ $hasSelectedCustomer ? 'text-indigo-100' : 'text-slate-400' }}">Interim Pre-Bill Slip</span>
                                        <span class="font-bold font-mono">{{ $hasSelectedCustomer ? '₹' . number_format($cartNet, 2) : 'Select Member' }}</span>
                                    </div>
                                </button>

                                <!-- Primary Option: Settle Bill [F8] (Opens payment options dialog) -->
                                <button type="button" wire:click="openSettleBillModal" wire:loading.attr="disabled"
                                    class="p-3.5 rounded-xl border border-emerald-600 bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-500 hover:to-teal-500 text-white text-left flex flex-col justify-between transition-all cursor-pointer active:scale-95 focus:outline-none focus:ring-2 focus:ring-emerald-400 shadow-sm"
                                    title="Choose payment option (Prepaid / Cash / UPI) and settle bill (F8)">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-extrabold text-sm flex items-center gap-1.5">
                                            <span>💳</span>
                                            <span>Settle Bill</span>
                                        </span>
                                        <kbd
                                            class="px-1.5 py-0.5 rounded bg-emerald-800/80 text-white font-bold text-[10px] border border-emerald-400/60">F8</kbd>
                                    </div>
                                    <div class="mt-1.5 flex items-center justify-between text-xs">
                                        <span class="text-emerald-100">Prepaid • Cash • UPI</span>
                                        <span class="font-black font-mono text-sm">Pay ₹{{ number_format($cartNet, 2) }} →</span>
                                    </div>
                                </button>
                            </div>
                        </div>
                        @endif
                    </div>
                @endif
            </div>
        </div>
        @endif

        <!-- ========================================== -->
        <!-- MODAL 1: Explicit Serving Selection Dialog -->
        <!-- ========================================== -->
        @if ($showServingModal)
            <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 backdrop-blur-xs p-4 animate-fade-in"
                role="dialog" aria-modal="true" aria-labelledby="serving-modal-title"
                @click.self="$wire.closeServingModal()"
                @keydown.escape.window="$wire.closeServingModal()">
                <div id="serving-modal-dialog" tabindex="-1"
                    class="bg-white border border-slate-200 rounded-3xl p-6 max-w-lg w-full shadow-2xl relative focus:outline-none"
                    x-init="$nextTick(() => $el.focus())" @keydown.arrow-down.prevent.stop="navigateServings('down')"
                    @keydown.arrow-up.prevent.stop="navigateServings('up')" @keydown.enter.prevent.stop="selectServing()"
                    @keydown.escape.prevent.stop="$wire.closeServingModal()" @keydown.1.prevent.stop="selectServingByIndex(0)"
                    @keydown.2.prevent.stop="selectServingByIndex(1)" @keydown.3.prevent.stop="selectServingByIndex(2)">

                    <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4">
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-amber-700">Serving Size
                                Selection</span>
                            <h3 id="serving-modal-title" class="text-lg font-bold text-slate-900 mt-0.5">{{ $servingItemName }}
                            </h3>
                            <p class="text-xs text-slate-500 mt-0.5">{{ $servingItemStockText }}</p>
                        </div>
                        <button wire:click="closeServingModal" type="button"
                            class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer"
                            aria-label="Close serving dialog">×</button>
                    </div>

                    <p class="text-xs text-slate-600 mb-4">
                        This item has multiple configured serving sizes. Select unit with number key [1, 2, 3] or navigate with
                        Arrow keys and press <kbd
                            class="px-1 py-0.5 rounded bg-slate-100 text-amber-800 font-bold border border-slate-300">Enter</kbd>:
                    </p>

                    <div class="space-y-2.5 mb-6">
                        @foreach ($servingItemOptions as $sIdx => $sOpt)
                            <div id="serving-option-{{ $sIdx }}" wire:click="selectServingAndAddToCart({{ $sOpt['tariff_id'] }})"
                                @mouseenter="highlightedServingIdx = {{ $sIdx }}"
                                class="p-3.5 rounded-2xl border cursor-pointer flex items-center justify-between text-xs transition-all"
                                :class="highlightedServingIdx === {{ $sIdx }} ? 'bg-amber-50 border-amber-500 ring-2 ring-amber-400 text-slate-900 shadow-md font-semibold' : 'bg-slate-50 border-slate-200 text-slate-700 hover:bg-slate-100'">
                                <div class="flex items-center space-x-3">
                                    <span
                                        class="w-6 h-6 rounded-lg font-mono font-bold flex items-center justify-center text-xs border shadow-2xs transition-colors"
                                        :class="highlightedServingIdx === {{ $sIdx }} ? 'bg-amber-500 text-slate-950 border-amber-600 font-extrabold' : 'bg-white text-amber-700 border-slate-300'">
                                        {{ $sIdx + 1 }}
                                    </span>
                                    <div>
                                        <div class="font-bold text-slate-900 text-sm flex items-center gap-2 flex-wrap">
                                            <span>{{ $sOpt['serving_name'] }}</span>
                                            @if (!empty($sOpt['promo_badge']))
                                                <span
                                                    class="text-[10px] px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 font-bold">
                                                    🎁 {{ $sOpt['promo_badge'] }}
                                                </span>
                                            @endif
                                        </div>
                                        <div class="text-[11px] text-slate-500 font-mono mt-0.5">
                                            Rate: ₹{{ number_format($sOpt['rate_paise'] / 100, 2) }} + {{ $sOpt['tax_percent'] }}%
                                            GST
                                        </div>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <div class="font-bold font-mono text-base text-amber-700">
                                        ₹{{ number_format($sOpt['net_rate_paise'] / 100, 2) }}
                                    </div>
                                    <span class="text-[10px] text-slate-500">Press {{ $sIdx + 1 }} or ↵</span>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div class="flex items-center justify-between pt-3 border-t border-slate-200">
                        <span class="text-[11px] text-slate-500 font-mono">[Esc] Cancel without adding</span>
                        <button wire:click="closeServingModal" type="button"
                            class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                            Cancel
                        </button>
                    </div>
                </div>
            </div>
        @endif

        <!-- ========================================== -->
        <!-- MODAL 2: Payment Tender Confirmation Dialog -->
        <!-- ========================================== -->
        @if ($showPaymentConfirmModal)
            @php
                $isPrepaid = $pendingTenderType === 'prepaid';
                $totalPaise = (int) round(($cartNet + $tipAmount) * 100);
                $hasSufficient = !$isPrepaid || ($selectedMember && $memberWalletBalancePaise >= $totalPaise);
                $canUsePrepaid = (bool) $selectedMember;
                $tenderLabel = match ($pendingTenderType) {
                    'prepaid' => 'Prepaid Wallet',
                    'cash' => 'Cash Payment',
                    'digital' => 'UPI / Card Digital',
                    default => strtoupper($pendingTenderType ?? '')
                };
            @endphp
            <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 backdrop-blur-xs p-4 animate-fade-in"
                role="dialog" aria-modal="true" aria-labelledby="payment-confirm-title"
                @click.self="$wire.closePaymentConfirmModal()"
                @keydown.escape.window="$wire.closePaymentConfirmModal()">
                <div
                    class="bg-white border border-slate-200 rounded-3xl p-6 max-w-lg w-full shadow-2xl relative text-slate-900">

                    <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4">
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-amber-700">Payment
                                Authorization</span>
                            <h3 id="payment-confirm-title" class="text-lg font-bold text-slate-900 mt-0.5">Confirm Bill
                                Settlement</h3>
                        </div>
                        <button wire:click="closePaymentConfirmModal" type="button"
                            class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer"
                            aria-label="Cancel checkout">×</button>
                    </div>

                    <div class="space-y-4 mb-6 text-xs">
                        <!-- 3-Way Payment Method Selector inside Settle Bill Dialog -->
                        <div>
                            <div class="text-[10px] uppercase font-bold tracking-wider text-slate-500 mb-2 flex items-center justify-between">
                                <span>Select Payment Method</span>
                                <span class="font-mono text-amber-700">Press 1, 2, or 3</span>
                            </div>
                            <div class="grid grid-cols-3 gap-2">
                                <button type="button" wire:click="selectPendingTender('prepaid')" @if (!$canUsePrepaid) disabled @endif
                                    class="p-2.5 rounded-xl border text-left transition-all flex flex-col justify-between {{ $pendingTenderType === 'prepaid' ? 'bg-amber-500 border-amber-600 text-slate-950 shadow-sm ring-2 ring-amber-400/60' : ($canUsePrepaid ? 'bg-slate-50 hover:bg-amber-50 border-slate-200 text-slate-800 cursor-pointer' : 'bg-slate-100 border-slate-200 text-slate-400 cursor-not-allowed opacity-60') }}">
                                    <div class="flex items-center justify-between gap-1">
                                        <span class="font-bold text-[11px]">Prepaid</span>
                                        <kbd class="px-1 py-0.2 rounded text-[9px] font-mono font-bold border {{ $pendingTenderType === 'prepaid' ? 'bg-white/80 text-slate-950 border-amber-600/40' : 'bg-white text-slate-600 border-slate-300' }}">1</kbd>
                                    </div>
                                    <div class="mt-1 font-mono text-[10px] truncate {{ $pendingTenderType === 'prepaid' ? 'text-slate-900 font-bold' : 'text-slate-500' }}">
                                        {{ $canUsePrepaid ? '₹' . number_format($memberWalletBalancePaise / 100, 0) : 'No Member' }}
                                    </div>
                                </button>

                                <button type="button" wire:click="selectPendingTender('cash')"
                                    class="p-2.5 rounded-xl border text-left transition-all flex flex-col justify-between cursor-pointer {{ $pendingTenderType === 'cash' ? 'bg-emerald-600 border-emerald-700 text-white shadow-sm ring-2 ring-emerald-400/60' : 'bg-slate-50 hover:bg-emerald-50 border-slate-200 text-slate-800' }}">
                                    <div class="flex items-center justify-between gap-1">
                                        <span class="font-bold text-[11px]">Cash</span>
                                        <kbd class="px-1 py-0.2 rounded text-[9px] font-mono font-bold border {{ $pendingTenderType === 'cash' ? 'bg-emerald-700 text-white border-emerald-400' : 'bg-white text-slate-600 border-slate-300' }}">2</kbd>
                                    </div>
                                    <div class="mt-1 text-[10px] {{ $pendingTenderType === 'cash' ? 'text-emerald-100' : 'text-slate-500' }}">
                                        Till Drawer
                                    </div>
                                </button>

                                <button type="button" wire:click="selectPendingTender('digital')"
                                    class="p-2.5 rounded-xl border text-left transition-all flex flex-col justify-between cursor-pointer {{ $pendingTenderType === 'digital' ? 'bg-blue-600 border-blue-700 text-white shadow-sm ring-2 ring-blue-400/60' : 'bg-slate-50 hover:bg-blue-50 border-slate-200 text-slate-800' }}">
                                    <div class="flex items-center justify-between gap-1">
                                        <span class="font-bold text-[11px]">UPI / Card</span>
                                        <kbd class="px-1 py-0.2 rounded text-[9px] font-mono font-bold border {{ $pendingTenderType === 'digital' ? 'bg-blue-700 text-white border-blue-400' : 'bg-white text-slate-600 border-slate-300' }}">3</kbd>
                                    </div>
                                    <div class="mt-1 text-[10px] {{ $pendingTenderType === 'digital' ? 'text-blue-100' : 'text-slate-500' }}">
                                        QR / Bank
                                    </div>
                                </button>
                            </div>

                            @if ($selectedRoomReservation)
                                @php
                                    $folioSum = $selectedRoomReservation->getFolioSummary();
                                    $hasDeposit = $folioSum['security_deposit_paise'] > 0;
                                @endphp
                                <div class="mt-2.5 p-3 rounded-xl border {{ $hasDeposit ? 'bg-indigo-50 border-indigo-200' : 'bg-amber-50 border-amber-200' }}">
                                    <div class="flex items-center justify-between gap-2">
                                        <div>
                                            <div class="text-xs font-extrabold {{ $hasDeposit ? 'text-indigo-950' : 'text-amber-950' }}">
                                                🛏️ Charge to Room Folio — {{ $selectedRoomReservation->facility->name }}
                                            </div>
                                            <div class="text-[11px] {{ $hasDeposit ? 'text-indigo-700' : 'text-amber-800' }}">
                                                Deposit: ₹{{ number_format($folioSum['security_deposit_paise'] / 100, 2) }} • Folio Used: ₹{{ number_format($folioSum['folio_charges_paise'] / 100, 2) }}
                                            </div>
                                        </div>
                                        @if ($hasDeposit)
                                            <button type="button" wire:click="chargeToRoomFolio"
                                                class="px-3 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-extrabold text-xs shadow-xs cursor-pointer shrink-0">
                                                Post ₹{{ number_format($cartNet, 2) }} to Folio →
                                            </button>
                                        @else
                                            <span class="text-[10px] font-bold text-rose-700 bg-rose-100 px-2 py-1 rounded">Requires Security Deposit</span>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        </div>

                        <!-- Customer Details -->
                        <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200">
                            <div class="text-[10px] uppercase font-bold text-slate-500">Customer</div>
                            <div class="font-bold text-sm text-slate-900 mt-0.5">
                                @if ($selectedMember)
                                    {{ $selectedMember->person->first_name }} {{ $selectedMember->person->last_name }}
                                    ({{ $selectedMember->membership_number }})
                                @elseif ($selectedGuest)
                                    Guest: {{ $selectedGuest->name }}
                                @elseif ($isGuestSale && !empty($guestFirstName))
                                    Guest: {{ $guestFirstName }} {{ $guestLastName }}
                                @else
                                    Counter Guest
                                @endif
                            </div>
                        </div>

                        <!-- Floor Staff Bearer, Spot & Accompanying Guest Info -->
                        @if ($selectedWaiterId || $tableNumber || $accompanyingGuestName)
                            <div class="px-3.5 py-2 rounded-xl bg-slate-50 border border-slate-200 flex flex-wrap items-center justify-between gap-2 text-slate-600">
                                @if ($selectedWaiterId)
                                    @php $b = $this->waiters->firstWhere('id', $selectedWaiterId); @endphp
                                    <div>
                                        <span class="text-[10px] uppercase font-bold text-slate-400">Bearer:</span>
                                        <span class="font-bold text-slate-800 ml-1">{{ $b?->name ?? 'Unassigned' }} ({{ $b?->code }})</span>
                                    </div>
                                @endif
                                @if ($tableNumber)
                                    <div>
                                        <span class="text-[10px] uppercase font-bold text-slate-400">Spot:</span>
                                        <span class="font-bold text-slate-800 ml-1">{{ $tableNumber }}</span>
                                    </div>
                                @endif
                                @if ($accompanyingGuestName)
                                    <div>
                                        <span class="text-[10px] uppercase font-bold text-slate-400">Guest:</span>
                                        <span class="font-bold text-indigo-900 ml-1">👤 {{ $accompanyingGuestName }}</span>
                                    </div>
                                @endif
                            </div>
                        @endif

                        <!-- Optional Tip / Gratuity Section -->
                        <div class="p-3.5 rounded-2xl bg-amber-50/50 border border-amber-200 space-y-2">
                            <div class="flex justify-between items-center">
                                <span class="text-[11px] font-bold uppercase tracking-wider text-amber-900 flex items-center gap-1">
                                    <span>🎁</span>
                                    <span>Staff Tip / Gratuity (Optional)</span>
                                </span>
                                <span class="text-xs font-mono font-bold text-amber-700">+₹{{ number_format($tipAmount, 2) }}</span>
                            </div>
                            <div class="flex items-center gap-1.5">
                                <button type="button" wire:click="setTip(0)" class="px-2.5 py-1 text-xs rounded-xl border cursor-pointer font-bold {{ $tipAmount == 0 ? 'bg-amber-500 text-slate-950 border-amber-600 shadow-2xs' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50' }}">₹0</button>
                                <button type="button" wire:click="setTip(20)" class="px-2.5 py-1 text-xs rounded-xl border cursor-pointer font-bold {{ $tipAmount == 20 ? 'bg-amber-500 text-slate-950 border-amber-600 shadow-2xs' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50' }}">₹20</button>
                                <button type="button" wire:click="setTip(50)" class="px-2.5 py-1 text-xs rounded-xl border cursor-pointer font-bold {{ $tipAmount == 50 ? 'bg-amber-500 text-slate-950 border-amber-600 shadow-2xs' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50' }}">₹50</button>
                                <button type="button" wire:click="setTip(100)" class="px-2.5 py-1 text-xs rounded-xl border cursor-pointer font-bold {{ $tipAmount == 100 ? 'bg-amber-500 text-slate-950 border-amber-600 shadow-2xs' : 'bg-white text-slate-700 border-slate-300 hover:bg-slate-50' }}">₹100</button>
                                <div class="relative flex-1">
                                    <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center text-slate-400 text-xs font-bold">₹</span>
                                    <input type="number" step="1" min="0" wire:model.live.debounce.300ms="tipAmount" placeholder="Custom"
                                        class="w-full pl-6 pr-2 py-1 text-xs rounded-xl border border-slate-300 bg-white font-mono text-slate-900 focus:outline-none focus:ring-1 focus:ring-amber-500">
                                </div>
                            </div>
                        </div>

                        <!-- Tender Details & Amount -->
                        <div class="p-4 rounded-2xl bg-amber-50/70 border border-amber-300">
                            <div class="flex justify-between items-center text-slate-600 mb-1">
                                <span>Payment Method</span>
                                <span class="font-bold text-amber-800 font-mono text-sm">{{ $tenderLabel }}</span>
                            </div>
                            @if ($cartDiscount > 0)
                                <div class="flex justify-between items-center text-emerald-700 font-semibold mb-1.5">
                                    <span>Promo Savings Applied</span>
                                    <span class="font-mono">-₹{{ number_format($cartDiscount, 2) }}</span>
                                </div>
                            @endif
                            @if ($tipAmount > 0)
                                <div class="flex justify-between items-center text-amber-800 font-semibold mb-1.5">
                                    <span>Staff Tip Added</span>
                                    <span class="font-mono">+₹{{ number_format($tipAmount, 2) }}</span>
                                </div>
                            @endif
                                <div class="mt-2 pt-2 border-t border-amber-200 flex justify-between items-center">
                                    <span class="font-bold text-slate-900 text-sm">Total Amount Payable</span>
                                    <span
                                        class="text-2xl font-extrabold font-mono text-amber-700">₹{{ number_format($cartNet + $tipAmount, 2) }}</span>
                                </div>
                            </div>

                            <!-- Dynamic Scannable UPI QR when UPI/Digital Selected -->
                            @if ($pendingTenderType === 'digital')
                                @php
                                    $posQrNote = trim(($tableNumber ? $tableNumber . ' ' : '') . ($selectedMember?->membership_number ?? 'POS'));
                                    $posModalQr = $this->buildPosUpiQrPayload($totalPaise, $posQrNote, 136);
                                @endphp
                                @if ($posModalQr)
                                    <div class="space-y-1.5">
                                        <x-upi-qr-card :qr="$posModalQr" title="Customer Scan & Pay via UPI (Exact Amount)" />
                                        <button type="button" wire:click="openStandaloneUpiQrSlip"
                                            class="w-full py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 border border-blue-200 text-blue-800 text-[11px] font-bold cursor-pointer transition">
                                            🖨️ Print 80mm UPI Payment QR Slip
                                        </button>
                                    </div>
                                @else
                                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200 text-[11px] text-slate-600">
                                        No Club UPI ID configured yet. Add it under <strong>System Settings → Club Info</strong> or <strong>Bank Accounts</strong> to display live payment QR codes.
                                    </div>
                                @endif
                            @endif

                        <!-- Prepaid Specific Checks -->
                        @if ($isPrepaid)
                            <div
                                class="p-3.5 rounded-2xl {{ $hasSufficient ? 'bg-emerald-50 border border-emerald-300 text-emerald-900' : 'bg-rose-50 border border-rose-300 text-rose-900' }}">
                                <div class="flex justify-between">
                                    <span>Available Prepaid Balance:</span>
                                    <span
                                        class="font-mono font-bold">₹{{ number_format($memberWalletBalancePaise / 100, 2) }}</span>
                                </div>
                                @if ($hasSufficient)
                                    <div class="flex justify-between mt-1 text-[11px] text-slate-600">
                                        <span>Remaining Balance After Sale:</span>
                                        <span
                                            class="font-mono text-emerald-700 font-bold">₹{{ number_format(($memberWalletBalancePaise - $totalPaise) / 100, 2) }}</span>
                                    </div>
                                @else
                                    <div class="mt-2 font-bold text-[11px] text-rose-700">
                                        ⚠️ INSUFFICIENT BALANCE: Cannot settle bill. Strict no-credit policy enforced.
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>

                    <!-- Action Buttons: Enter to Confirm, Esc to Cancel -->
                    <div class="flex items-center justify-between gap-3 pt-3 border-t border-slate-200">
                        <button wire:click="closePaymentConfirmModal" type="button"
                            class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                            Cancel [Esc]
                        </button>

                        <button wire:click="confirmCheckout" wire:loading.attr="disabled" @if (!$hasSufficient || $isProcessingPayment) disabled @endif type="button"
                            class="flex-1 py-3 rounded-xl bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold text-xs shadow-md shadow-amber-500/20 active:scale-95 transition-all flex items-center justify-center gap-2 focus:outline-none focus:ring-2 focus:ring-amber-400 cursor-pointer {{ !$hasSufficient ? 'opacity-50 cursor-not-allowed' : '' }}">
                            <span wire:loading.remove wire:target="confirmCheckout">Confirm & Print Receipt [Enter] ↵</span>
                            <span wire:loading wire:target="confirmCheckout">Settling Bill...</span>
                        </button>
                    </div>
                </div>
            </div>
        @endif

        <!-- ========================================== -->
        <!-- MODAL 4: Reconcile & Close Counter Dialog -->
        <!-- ========================================== -->
        @if ($showCloseShiftModal)
            <div @click.self="$wire.closeCloseShiftModal()"
                @keydown.escape.window="$wire.closeCloseShiftModal()"
                class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 backdrop-blur-xs p-4 animate-fade-in"
                role="dialog" aria-modal="true" aria-labelledby="close-counter-dialog-title">
                <div
                    class="bg-white border border-slate-200 rounded-3xl p-6 sm:p-7 max-w-md w-full shadow-2xl relative text-slate-900">
                    <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4">
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-rose-600">Shift
                                Reconciliation</span>
                            <h3 id="close-counter-dialog-title" class="text-lg font-bold text-slate-900 mt-0.5">Reconcile &amp;
                                Close Counter</h3>
                        </div>
                        <button wire:click="closeCloseShiftModal" type="button"
                            class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer"
                            aria-label="Close dialog">×</button>
                    </div>

                <p class="text-xs text-slate-500 mb-4 leading-relaxed">
                    Count the physical currency notes and coins in the cash drawer. Prepaids and digital card/UPI tenders
                    reconcile automatically.
                </p>

                @php
                    $quickSummary = app(\App\Domain\Billing\Services\ShiftService::class)->getShiftTransactionDetails($activeShift);
                @endphp
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 mb-4">
                    <div class="p-2.5 rounded-xl bg-slate-50 border border-slate-200">
                        <span class="text-[10px] uppercase font-bold text-slate-500 block">Billed Sales</span>
                        <span class="text-sm font-extrabold font-mono text-slate-900 block">
                            ₹{{ number_format(($quickSummary['totals']['billed_turnover_paise'] ?? 0) / 100, 2) }}
                        </span>
                        <span class="text-[10px] text-slate-400 block">{{ $quickSummary['shift']['total_bills'] ?? 0 }} paid bills</span>
                    </div>
                    <div class="p-2.5 rounded-xl bg-emerald-50/70 border border-emerald-200">
                        <span class="text-[10px] uppercase font-bold text-emerald-800 block">Cash Sales</span>
                        <span class="text-sm font-extrabold font-mono text-emerald-900 block">
                            ₹{{ number_format(($quickSummary['tenders']['cash']['amount_paise'] ?? 0) / 100, 2) }}
                        </span>
                        <span class="text-[10px] text-emerald-700 block">{{ $quickSummary['tenders']['cash']['count'] ?? 0 }} orders</span>
                    </div>
                    <div class="p-2.5 rounded-xl bg-blue-50/70 border border-blue-200">
                        <span class="text-[10px] uppercase font-bold text-blue-800 block">UPI / Card</span>
                        <span class="text-sm font-extrabold font-mono text-blue-900 block">
                            ₹{{ number_format(($quickSummary['tenders']['digital']['amount_paise'] ?? 0) / 100, 2) }}
                        </span>
                        <span class="text-[10px] text-blue-700 block">{{ $quickSummary['tenders']['digital']['count'] ?? 0 }} orders</span>
                    </div>
                    <div class="p-2.5 rounded-xl bg-amber-50/70 border border-amber-200">
                        <span class="text-[10px] uppercase font-bold text-amber-800 block">Prepaid Wallet</span>
                        <span class="text-sm font-extrabold font-mono text-amber-900 block">
                            ₹{{ number_format(($quickSummary['tenders']['prepaid']['amount_paise'] ?? 0) / 100, 2) }}
                        </span>
                        <span class="text-[10px] text-amber-700 block">{{ $quickSummary['tenders']['prepaid']['count'] ?? 0 }} orders</span>
                    </div>
                </div>

                <form wire:submit.prevent="closeShift" class="space-y-4">
                    <div class="p-3.5 bg-slate-50 rounded-2xl border border-slate-200 flex items-center justify-between">
                        <div>
                            <span class="text-[10px] uppercase font-bold text-slate-500 block">Expected Closing Cash</span>
                            <span class="text-xs text-slate-400">Float + Cash Sales + Top-Ups − Drops &amp; Petty Cash</span>
                        </div>
                        <div class="text-right">
                            <span class="text-xl font-bold font-mono text-slate-900 block">
                                ₹{{ number_format($activeShift->calculateExpectedCashPaise() / 100, 2) }}
                            </span>
                            <button type="button" wire:click="fillExpectedCash"
                                class="text-[11px] font-bold text-amber-700 hover:text-amber-800 bg-amber-50 hover:bg-amber-100 border border-amber-200 px-2.5 py-1 rounded-lg mt-1 inline-flex items-center gap-1 transition-colors cursor-pointer">
                                <span>⚡ Match Expected</span>
                            </button>
                        </div>
                    </div>

                    <div>
                        <div class="flex items-center justify-between mb-1.5">
                            <label for="closing-cash-counted-input"
                                class="block text-xs font-bold uppercase tracking-wider text-slate-700">
                                Closing Cash Counted (₹)
                            </label>
                            @if ($closingCashCounted !== null && $closingCashCounted !== '')
                                @php
                                    $countedP = (int) round(((float) $closingCashCounted) * 100);
                                    $diffP = $countedP - $activeShift->calculateExpectedCashPaise();
                                @endphp
                                @if ($diffP === 0)
                                    <span class="text-[10px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded-md flex items-center gap-1">
                                        ✓ Drawer Balanced
                                    </span>
                                @elseif ($diffP < 0)
                                    <span class="text-[10px] font-bold text-rose-700 bg-rose-50 border border-rose-200 px-2 py-0.5 rounded-md flex items-center gap-1">
                                        ⚠️ Shortage: -₹{{ number_format(abs($diffP) / 100, 2) }}
                                    </span>
                                @else
                                    <span class="text-[10px] font-bold text-amber-700 bg-amber-50 border border-amber-200 px-2 py-0.5 rounded-md flex items-center gap-1">
                                        ⚠️ Surplus: +₹{{ number_format($diffP / 100, 2) }}
                                    </span>
                                @endif
                            @endif
                        </div>
                        <div class="relative">
                            <span
                                class="absolute left-4 top-3 text-slate-400 font-mono font-bold text-base pointer-events-none">₹</span>
                            <input type="number" id="closing-cash-counted-input" step="any" min="0" wire:model.live="closingCashCounted"
                                placeholder="Enter physical counted cash..."
                                autofocus
                                class="w-full bg-slate-50 border border-slate-300 rounded-xl pl-9 pr-4 py-3 text-slate-900 font-mono font-bold text-base focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                        <span class="text-[11px] text-slate-400 mt-1 block">
                            Type the physically counted drawer cash, or click "⚡ Match Expected" if drawer balances.
                        </span>
                    </div>

                    <div>
                        <label for="shift-notes-input"
                            class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Handover &amp; Variance Remarks
                        </label>
                        <input type="text" id="shift-notes-input" wire:model="shiftNotes"
                            placeholder="e.g. Exact cash balanced, or reason for shortage/surplus..."
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-xs text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        <span class="text-[10px] text-slate-400 mt-1 block">
                            Mandatory if closing cash does not match the expected drawer amount.
                        </span>
                    </div>

                    <div class="flex items-center justify-end space-x-2 pt-3 border-t border-slate-200">
                        <button type="button" wire:click="closeCloseShiftModal"
                            class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                            Cancel [Esc]
                        </button>
                        <button type="submit"
                            class="px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-white font-bold text-xs shadow-md shadow-rose-600/20 active:scale-95 transition-all cursor-pointer">
                            Close Shift
                        </button>
                    </div>
                </form>
                </div>
            </div>
        @endif
    @endif

    <!-- ========================================== -->
    <!-- MODAL 3: 80mm Thermal Receipt Preview Modal -->
    <!-- ========================================== -->
    @if ($showReceiptModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 backdrop-blur-xs p-4 animate-fade-in print:p-0 print:static print:bg-transparent print:backdrop-blur-none"
            role="dialog" aria-modal="true" aria-labelledby="receipt-modal-title"
            @click.self="$wire.closeReceiptModal()"
            @keydown.escape.window="$wire.closeReceiptModal()">
            <div
                class="bg-white text-slate-900 rounded-3xl p-6 max-w-sm w-full shadow-2xl relative border border-slate-200 print:shadow-none print:border-none print:p-0 print:max-w-none">
                <div class="flex items-center justify-between border-b border-slate-200 pb-3 mb-4 print:hidden no-print">
                    <div>
                        <span id="receipt-modal-title"
                            class="text-xs font-bold text-slate-500 uppercase tracking-wider">
                            @if ($isShiftHandoverSlip)
                                📋 Shift Handover Summary Slip
                            @elseif ($isOrderTicketReceipt)
                                🧾 Order Ticket (OT)
                            @elseif ($isTableCheckReceipt)
                                🍽️ Table Check / Pre-Bill
                            @elseif ($isUpiQrSlip)
                                📱 UPI Payment QR Slip
                            @else
                                80mm Thermal Receipt
                            @endif
                        </span>
                        @if ($isShiftHandoverSlip)
                            <div class="text-[11px] text-amber-700 font-semibold mt-0.5">
                                Official cash handover summary. Attach slip to physical cash deposit.
                            </div>
                        @elseif ($isOrderTicketReceipt)
                            <div class="text-[11px] text-amber-700 font-semibold mt-0.5">
                                Pin OT on service desk &amp; serve table. Closing returns to Bar Tables.
                            </div>
                        @elseif ($isTableCheckReceipt)
                            <div class="text-[11px] text-indigo-700 font-semibold mt-0.5">
                                Deliver slip to table. Settle payment upon bearer's return.
                            </div>
                        @elseif ($lastReceiptNumber)
                            <div class="text-[11px] font-mono text-slate-800 font-semibold mt-0.5">Reference:
                                {{ $lastReceiptNumber }}
                            </div>
                        @endif
                    </div>
                    <button wire:click="closeReceiptModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer print:hidden no-print"
                        aria-label="Close receipt">×</button>
                </div>

                <!-- Receipt Paper Simulation -->
                <div id="printable-pos-receipt" data-print-document="modal"
                    class="bg-amber-50/40 p-4 rounded-xl border border-dashed border-slate-300 shadow-inner max-h-96 overflow-y-auto print:max-h-none print:overflow-visible print:border-none print:bg-white print:p-0 print:w-fit print:max-w-full print:mx-auto">
                    <pre class="m-0 font-mono text-[11px] leading-relaxed whitespace-pre overflow-x-auto text-slate-800 print:overflow-visible print:text-black print:p-0 print:text-[9.5pt] print:leading-snug">{{ $receiptContent }}</pre>
                    @if ($receiptUpiQr)
                        <x-upi-qr-card :qr="$receiptUpiQr" title="Scan & Pay via Any UPI App" :compact="true" />
                    @endif
                </div>

                <div class="mt-5 flex flex-col sm:flex-row items-center justify-between gap-2.5 print:hidden no-print">
                    <button onclick="window.print()" type="button"
                        class="w-full sm:flex-1 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs transition-colors flex items-center justify-center gap-1.5 focus:outline-none focus:ring-2 focus:ring-slate-900 cursor-pointer print:hidden no-print">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                        </svg>
                        <span>{{ $isShiftHandoverSlip ? 'Print Handover Slip [P]' : ($isOrderTicketReceipt ? 'Print Order Ticket [P]' : ($isTableCheckReceipt ? 'Print Table Check [P]' : 'Print Receipt [P]')) }}</span>
                    </button>
                    
                    @if ($isTableCheckReceipt && !empty($cart) && !$activeHeldTabId)
                        <button wire:click="holdCurrentCart" type="button"
                            class="w-full sm:w-auto px-4 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 font-bold text-xs transition-colors flex items-center justify-center gap-1 cursor-pointer print:hidden no-print"
                            title="Park this order as a running tab while bearer is at the table">
                            <span>🍸 Park Tab</span>
                        </button>
                    @endif

                    <button wire:click="closeReceiptModal" type="button"
                        class="w-full sm:w-auto px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold text-xs transition-colors focus:outline-none focus:ring-2 focus:ring-slate-300 cursor-pointer print:hidden no-print">
                        {{ $isShiftHandoverSlip ? 'Close & Finish [Esc]' : ($isTableCheckReceipt ? 'Back to POS [Esc]' : 'Done / Next [Esc]') }}
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 5: Hold / Park Bar Tab Modal         -->
    <!-- ========================================== -->
    @if ($showHoldTabModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="hold-tab-dialog-title"
            @click.self="$wire.closeHoldTabModal()"
            @keydown.escape.window="$wire.closeHoldTabModal()">
            <div
                class="bg-white border border-slate-200 rounded-3xl p-6 sm:p-7 max-w-md w-full shadow-2xl relative text-slate-900">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4">
                    <div class="flex items-center gap-2.5">
                        <span
                            class="w-8 h-8 rounded-xl bg-amber-100 text-amber-800 flex items-center justify-center text-base font-bold shadow-2xs">
                            🍸
                        </span>
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-amber-700">Bar / Lounge
                                Order</span>
                            <h3 id="hold-tab-dialog-title" class="text-lg font-bold text-slate-900 mt-0.5">
                                {{ $activeHeldTabId ? 'Update Held Tab' : 'Hold / Park Running Tab' }}
                            </h3>
                        </div>
                    </div>
                    <button wire:click="closeHoldTabModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer"
                        aria-label="Close dialog">×</button>
                </div>

                <div class="space-y-4">
                    <!-- Member / Guest Summary -->
                    <div
                        class="p-3.5 bg-amber-50/60 rounded-2xl border border-amber-200 text-xs text-slate-700 flex items-center justify-between">
                        <div>
                            <span class="text-[10px] uppercase font-bold text-amber-800 block">Customer</span>
                            <span class="font-bold text-slate-900 text-sm">
                                @if ($selectedMember)
                                    {{ $selectedMember->person->first_name }} {{ $selectedMember->person->last_name }}
                                    ({{ $selectedMember->membership_number }})
                                @elseif ($selectedRoomReservation)
                                    🏨 {{ $selectedRoomReservation->room->room_number }} •
                                    {{ $selectedRoomReservation->primaryGuest?->full_name }}
                                @elseif ($selectedGuest)
                                    👤 {{ $selectedGuest->name }}
                                @endif
                            </span>
                        </div>
                        <div class="text-right">
                            <span class="text-[10px] uppercase font-bold text-amber-800 block">Current Amount</span>
                            <span class="text-base font-extrabold font-mono text-amber-900">
                                ₹{{ number_format($cartNet, 2) }}
                            </span>
                        </div>
                    </div>

                    <!-- Table / Stool Identifier -->
                    <div>
                        <label for="tab-table-identifier-input"
                            class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Table / Bar Stool / Area <span class="text-slate-400 font-normal">(Optional)</span>
                        </label>
                        <input type="text" id="tab-table-identifier-input" wire:model="tabTableIdentifier"
                            placeholder="e.g. Table 4, Bar Stool 3, Poolside" autofocus
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-slate-900 text-sm font-semibold focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none transition-colors">
                    </div>

                    <!-- Accompanying Guest Name -->
                    <div>
                        <label for="tab-guest-name-input"
                            class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Accompanying Guest Name <span class="text-slate-400 font-normal">(Optional)</span>
                        </label>
                        <input type="text" id="tab-guest-name-input" wire:model="accompanyingGuestName"
                            placeholder="e.g. Suresh Menon"
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-slate-900 text-sm font-semibold focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none transition-colors">
                    </div>

                    <!-- Notes -->
                    <div>
                        <label for="tab-notes-input"
                            class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Staff Remark / Note <span class="text-slate-400 font-normal">(Optional)</span>
                        </label>
                        <input type="text" id="tab-notes-input" wire:model="tabNotes"
                            placeholder="e.g. Round 1 drinks, waiting for starters"
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-slate-900 text-sm focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none transition-colors">
                    </div>

                    <p
                        class="text-[11px] text-slate-500 leading-relaxed bg-slate-50 p-2.5 rounded-xl border border-slate-200">
                        🔒 <strong>Zero-Credit Policy:</strong> Held tabs are in-session draft orders. Stock and journals
                        update only when settled by card, cash, or digital tender before the member leaves.
                    </p>

                    <!-- Buttons -->
                    <div class="flex items-center justify-end space-x-2 pt-3 border-t border-slate-200">
                        <button type="button" wire:click="closeHoldTabModal"
                            class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                            Cancel [Esc]
                        </button>
                        <button type="button" wire:click="holdCurrentCart"
                            class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold text-xs shadow-md shadow-amber-500/20 active:scale-95 transition-all flex items-center gap-1.5 cursor-pointer">
                            <span>Hold Tab & Clear Workspace [Enter]</span>
                            <kbd
                                class="px-1.5 py-0.2 rounded bg-white/80 text-slate-950 border border-amber-600 font-mono text-[10px] font-bold">↵</kbd>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 6: All Held Tabs Manager Modal       -->
    <!-- ========================================== -->
    @if ($showHeldTabsListModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="held-tabs-manager-dialog-title"
            @click.self="$wire.closeHeldTabsListModal()"
            @keydown.escape.window="$wire.closeHeldTabsListModal()">
            <div
                class="bg-white border border-slate-200 rounded-3xl p-6 sm:p-7 max-w-3xl w-full shadow-2xl relative text-slate-900 max-h-[85vh] flex flex-col">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4 shrink-0">
                    <div class="flex items-center gap-2.5">
                        <span
                            class="w-8 h-8 rounded-xl bg-amber-100 text-amber-800 flex items-center justify-center text-base font-bold shadow-2xs">
                            🍸
                        </span>
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-amber-700">Bar Tabs
                                Manager</span>
                            <h3 id="held-tabs-manager-dialog-title" class="text-lg font-bold text-slate-900 mt-0.5">
                                Active Running Tabs ({{ $heldTabs->count() }})
                            </h3>
                        </div>
                    </div>
                    <button wire:click="closeHeldTabsListModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer"
                        aria-label="Close dialog">×</button>
                </div>

                <!-- Search Input for tabs -->
                <div class="mb-4 shrink-0">
                    <input type="text" wire:model.live.debounce.150ms="heldTabSearch"
                        placeholder="Filter by member name, membership #, table #, tab #..."
                        class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-slate-900 text-xs font-semibold focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none transition-colors">
                </div>

                <!-- Scrollable Grid of Tabs -->
                <div class="overflow-y-auto flex-1 space-y-3 pr-1">
                    @forelse ($heldTabs as $tab)
                        <div
                            class="p-4 rounded-2xl border transition-all flex flex-col sm:flex-row sm:items-center justify-between gap-3 {{ $activeHeldTabId === $tab->id ? 'bg-amber-50/70 border-amber-400 ring-2 ring-amber-400/40' : 'bg-slate-50 hover:bg-slate-100/70 border-slate-200' }}">
                            <div class="space-y-1 flex-1">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="font-extrabold text-sm text-slate-900">{{ $tab->customer_display_name }}</span>
                                    <span
                                        class="px-2 py-0.5 rounded bg-slate-200 text-slate-700 font-mono text-[10px] font-bold">
                                        {{ $tab->tab_number }}
                                    </span>
                                    @if ($tab->table_identifier)
                                        <span
                                            class="px-2 py-0.5 rounded bg-amber-200 text-amber-950 font-mono text-[10px] font-bold">
                                            📍 {{ $tab->table_identifier }}
                                        </span>
                                    @endif
                                    @if ($tab->accompanying_guest_name)
                                        <span
                                            class="px-2 py-0.5 rounded bg-indigo-100 text-indigo-900 font-sans text-[10px] font-bold">
                                            👤 Guest: {{ $tab->accompanying_guest_name }}
                                        </span>
                                    @endif
                                    @if ($activeHeldTabId === $tab->id)
                                        <span
                                            class="px-2 py-0.5 rounded-full bg-amber-500 text-slate-950 text-[10px] font-extrabold uppercase tracking-wide">
                                            Currently Active
                                        </span>
                                    @endif
                                </div>
                                <div class="text-xs text-slate-500 flex items-center gap-2 flex-wrap">
                                    <span>{{ $tab->items_count }} items</span>
                                    <span>•</span>
                                    <span>Parked {{ $tab->held_at ? $tab->held_at->diffForHumans() : 'recently' }}</span>
                                    @if ($tab->notes)
                                        <span>•</span>
                                        <span class="text-slate-600 italic">"{{ $tab->notes }}"</span>
                                    @endif
                                </div>
                            </div>

                            <div class="flex items-center justify-between sm:justify-end gap-3 shrink-0">
                                <div class="text-right">
                                    <div class="text-base font-mono font-black text-amber-900">
                                        ₹{{ number_format($tab->total_amount, 2) }}
                                    </div>
                                </div>
                                <div class="flex items-center gap-1.5">
                                    <button type="button" wire:click="printHeldTabTableCheck({{ $tab->id }})"
                                        class="px-2.5 py-1.5 rounded-xl bg-indigo-50 hover:bg-indigo-100 text-indigo-900 border border-indigo-200 font-bold text-xs shadow-2xs transition-all cursor-pointer flex items-center gap-1"
                                        title="Print Table Check slip for bearer">
                                        <span>📄 Check</span>
                                    </button>
                                    <button type="button" wire:click="loadHeldTab({{ $tab->id }})"
                                        class="px-3 py-1.5 rounded-xl bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold text-xs shadow-xs transition-all cursor-pointer">
                                        Open Tab ↵
                                    </button>
                                    <button type="button" wire:click="voidActiveHeldTab('Voided from manager')"
                                        wire:confirm="Are you sure you want to void this open tab?"
                                        class="px-2 py-1.5 rounded-xl text-rose-600 hover:bg-rose-50 text-xs font-semibold cursor-pointer">
                                        Void
                                    </button>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="text-center py-8 text-slate-400">
                            <span class="text-3xl block mb-2">🍸</span>
                            <span class="text-xs font-medium">No held tabs found.</span>
                        </div>
                    @endforelse
                </div>

                <div class="pt-4 border-t border-slate-200 mt-4 flex items-center justify-between shrink-0">
                    <span class="text-xs text-slate-500">
                        Max capacity: {{ $maxHeldTabs }} concurrent tabs
                    </span>
                    <button type="button" wire:click="closeHeldTabsListModal"
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold cursor-pointer">
                        Close [Esc]
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 7: Unsettled Walk-Out Recording Dialog -->
    <!-- ========================================== -->
    @if ($showUnsettledWalkoutModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="unsettled-modal-title"
            @click.self="$wire.closeUnsettledWalkoutModal()"
            @keydown.escape.window="$wire.closeUnsettledWalkoutModal()">
            <div class="bg-white border-2 border-rose-500 rounded-3xl p-6 max-w-lg w-full shadow-2xl relative text-slate-900">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4">
                    <div class="flex items-center gap-2.5">
                        <span class="w-9 h-9 rounded-2xl bg-rose-100 text-rose-700 flex items-center justify-center text-lg font-bold">
                            🚶
                        </span>
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-rose-700">Immediate Action Required</span>
                            <h3 id="unsettled-modal-title" class="text-lg font-black text-slate-900 mt-0.5">Record Unsettled Walk-Out Bill</h3>
                        </div>
                    </div>
                    <button wire:click="closeUnsettledWalkoutModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer">×</button>
                </div>

                <div class="space-y-4 text-xs">
                    <!-- Member Summary -->
                    <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200 flex justify-between items-center">
                        <div>
                            <span class="text-[10px] uppercase font-bold text-slate-400 block">Member Account</span>
                            <span class="font-bold text-sm text-slate-900">
                                {{ $selectedMember?->person?->first_name }} {{ $selectedMember?->person?->last_name }}
                                ({{ $selectedMember?->membership_number }})
                            </span>
                        </div>
                        <div class="text-right">
                            <span class="text-[10px] uppercase font-bold text-slate-400 block">Bill Amount</span>
                            <span class="text-lg font-extrabold font-mono text-rose-700">₹{{ number_format($cartNet, 2) }}</span>
                        </div>
                    </div>

                    <!-- Serving Bearer & Table Confirmation -->
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label for="walkout-waiter-select" class="block text-[11px] font-bold uppercase text-slate-700 mb-1">
                                Serving Bearer / Waiter
                            </label>
                            <select id="walkout-waiter-select" wire:model.live="selectedWaiterId"
                                class="w-full py-2 px-3 text-xs rounded-xl bg-slate-50 border border-slate-300 font-semibold focus:outline-none focus:ring-1 focus:ring-rose-500">
                                <option value="">-- Direct Counter / Unassigned --</option>
                                @foreach ($this->waiters as $w)
                                    <option value="{{ $w->id }}">{{ $w->code }} - {{ $w->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="walkout-table-input" class="block text-[11px] font-bold uppercase text-slate-700 mb-1">
                                Table / Area Spot
                            </label>
                            <input type="text" id="walkout-table-input" wire:model.live="tableNumber" placeholder="e.g. Table 4 / Bar Stool"
                                class="w-full py-2 px-3 text-xs rounded-xl bg-slate-50 border border-slate-300 font-semibold focus:outline-none focus:ring-1 focus:ring-rose-500">
                        </div>
                    </div>

                    <!-- Reason Description -->
                    <div>
                        <label for="walkout-reason-input" class="block text-[11px] font-bold uppercase text-slate-700 mb-1">
                            Walk-Out Circumstances / Remarks
                        </label>
                        <textarea id="walkout-reason-input" wire:model="unsettledWalkoutReason" rows="2"
                            placeholder="e.g. Member consumed peg at counter and left premises before paying..."
                            class="w-full py-2 px-3 text-xs rounded-xl bg-slate-50 border border-slate-300 text-slate-900 focus:outline-none focus:ring-1 focus:ring-rose-500"></textarea>
                    </div>

                    <!-- Crucial Accounting & Inventory Notice -->
                    <div class="p-3 rounded-2xl bg-amber-50 border border-amber-300 text-amber-950 text-[11px] space-y-1.5 leading-relaxed">
                        <div class="font-bold flex items-center gap-1 text-amber-900">
                            <span>🔒</span>
                            <span>Inventory & Enforced Settlement Protocol</span>
                        </div>
                        <div>
                            1. <strong>Cellar Stock Deducted Now:</strong> Physical alcohol and food inventory will be immediately deducted so cellar books have zero stock discrepancy.
                        </div>
                        <div>
                            2. <strong>Account Ordering Lockout:</strong> This member will be immediately blocked from placing future orders at any counter until this bill is settled.
                        </div>
                    </div>
                </div>

                <div class="mt-5 flex items-center justify-between gap-3 pt-3 border-t border-slate-200">
                    <button wire:click="closeUnsettledWalkoutModal" type="button"
                        class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                        Cancel
                    </button>
                    <button wire:click="recordUnsettledWalkout" type="button"
                        class="flex-1 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-white font-extrabold text-xs shadow-md shadow-rose-600/30 active:scale-95 transition-all flex items-center justify-center gap-1.5 cursor-pointer">
                        <span>Confirm & Record Unsettled Walk-Out</span>
                        <span>✓</span>
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 8: Outstanding Walk-Out Dues Settlement -->
    <!-- ========================================== -->
    @if ($showOutstandingDuesModal && !empty($outstandingBillsList))
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="outstanding-dues-title"
            @click.self="$wire.closeOutstandingDuesModal()"
            @keydown.escape.window="$wire.closeOutstandingDuesModal()">
            <div class="bg-white border-2 border-rose-500 rounded-3xl p-6 sm:p-7 max-w-xl w-full shadow-2xl relative text-slate-900 max-h-[90vh] flex flex-col">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4 shrink-0">
                    <div class="flex items-center gap-2.5">
                        <span class="w-10 h-10 rounded-2xl bg-rose-600 text-white flex items-center justify-center text-xl font-bold shadow-sm">
                            ⚠️
                        </span>
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-rose-700">Enforced By-Law Policy</span>
                            <h3 id="outstanding-dues-title" class="text-lg font-black text-slate-900 mt-0.5">
                                Outstanding Walk-Out Dues ({{ count($outstandingBillsList) }})
                            </h3>
                        </div>
                    </div>
                    <button wire:click="closeOutstandingDuesModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer">×</button>
                </div>

                <div class="p-3 rounded-2xl bg-rose-50 border border-rose-200 text-rose-900 text-xs mb-4 shrink-0 leading-relaxed">
                    <strong>{{ $selectedMember?->person?->first_name }} {{ $selectedMember?->person?->last_name }} ({{ $selectedMember?->membership_number }})</strong> has unpaid walk-out bill(s) from a previous visit. Under Club Rules, outstanding dues must be settled in full before placing any new order.
                </div>

                <!-- Scrollable Bills List -->
                <div class="space-y-3 overflow-y-auto pr-1 flex-1 mb-4 text-xs">
                    @foreach ($outstandingBillsList as $b)
                        <div class="p-4 rounded-2xl border transition-all cursor-pointer {{ $settlingBillId === $b['id'] ? 'bg-amber-50/70 border-amber-500 ring-2 ring-amber-400' : 'bg-slate-50 border-slate-200 hover:bg-slate-100/70' }}"
                            wire:click="$set('settlingBillId', {{ $b['id'] }})">
                            <div class="flex items-start justify-between">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono font-bold text-slate-900">{{ $b['bill_number'] }}</span>
                                        <span class="px-2 py-0.5 rounded-md bg-rose-100 text-rose-800 text-[10px] font-bold uppercase">Unsettled</span>
                                    </div>
                                    <div class="text-[11px] text-slate-500 mt-0.5">
                                        {{ $b['created_at'] }} • {{ $b['table_number'] }}
                                    </div>
                                </div>
                                <div class="text-right">
                                    <span class="text-base font-extrabold font-mono text-slate-900">₹{{ number_format($b['net_amount'], 2) }}</span>
                                </div>
                            </div>

                            <div class="mt-2.5 pt-2 border-t border-slate-200/80 flex flex-wrap items-center justify-between text-[11px] text-slate-600 gap-1">
                                <div>
                                    <span class="font-semibold text-slate-500">Items:</span>
                                    <span>{{ $b['lines'] }}</span>
                                </div>
                                <div>
                                    <span class="font-semibold text-slate-500">Bearer:</span>
                                    <span class="font-bold text-amber-800">{{ $b['waiter_name'] }}</span>
                                </div>
                            </div>
                            <div class="mt-1 text-[10px] text-slate-400 italic">
                                Reason: {{ $b['unsettled_reason'] }}
                            </div>
                        </div>
                    @endforeach
                </div>

                <!-- Settlement Tender & Tip Box for Selected Bill -->
                @php
                    $activeSettlingBill = collect($outstandingBillsList)->firstWhere('id', $settlingBillId);
                    $billAmount = (float) ($activeSettlingBill['net_amount'] ?? 0);
                    $totalSettlingPayable = $billAmount + $settlingBillTipAmount;
                    $hasSufficientPrepaid = ($selectedMember && $memberWalletBalancePaise >= (int) round($totalSettlingPayable * 100));
                @endphp
                <div class="p-4 rounded-2xl bg-slate-50 border border-slate-200 space-y-3 shrink-0 text-xs">
                    <div class="flex items-center justify-between">
                        <span class="font-bold text-slate-700">Settling: {{ $activeSettlingBill['bill_number'] ?? 'Bill' }}</span>
                        <span class="font-mono text-base font-extrabold text-amber-700">
                            Total: ₹{{ number_format($totalSettlingPayable, 2) }}
                        </span>
                    </div>

                    <!-- Optional Gratuity / Tip for Serving Bearer -->
                    <div class="p-2.5 rounded-xl bg-white border border-slate-200 space-y-1.5">
                        <div class="flex justify-between items-center text-[11px]">
                            <span class="font-semibold text-slate-600">Bearer Tip / Gratuity (Optional)</span>
                            <span class="font-mono font-bold text-amber-700">+₹{{ number_format($settlingBillTipAmount, 2) }}</span>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button type="button" wire:click="$set('settlingBillTipAmount', 0)" class="px-2 py-0.5 text-xs rounded-lg border cursor-pointer font-bold {{ $settlingBillTipAmount == 0 ? 'bg-amber-500 text-slate-950 border-amber-600' : 'bg-slate-50 text-slate-600 border-slate-200' }}">₹0</button>
                            <button type="button" wire:click="$set('settlingBillTipAmount', 20)" class="px-2 py-0.5 text-xs rounded-lg border cursor-pointer font-bold {{ $settlingBillTipAmount == 20 ? 'bg-amber-500 text-slate-950 border-amber-600' : 'bg-slate-50 text-slate-600 border-slate-200' }}">₹20</button>
                            <button type="button" wire:click="$set('settlingBillTipAmount', 50)" class="px-2 py-0.5 text-xs rounded-lg border cursor-pointer font-bold {{ $settlingBillTipAmount == 50 ? 'bg-amber-500 text-slate-950 border-amber-600' : 'bg-slate-50 text-slate-600 border-slate-200' }}">₹50</button>
                            <button type="button" wire:click="$set('settlingBillTipAmount', 100)" class="px-2 py-0.5 text-xs rounded-lg border cursor-pointer font-bold {{ $settlingBillTipAmount == 100 ? 'bg-amber-500 text-slate-950 border-amber-600' : 'bg-slate-50 text-slate-600 border-slate-200' }}">₹100</button>
                            <div class="relative flex-1">
                                <span class="absolute inset-y-0 left-0 pl-2 flex items-center text-slate-400 text-xs">₹</span>
                                <input type="number" step="1" min="0" wire:model.live="settlingBillTipAmount" placeholder="Custom"
                                    class="w-full pl-5 pr-2 py-0.5 text-xs rounded-lg border border-slate-200 bg-white font-mono focus:outline-none">
                            </div>
                        </div>
                    </div>

                    <!-- Tender Selector Buttons -->
                    <div class="grid grid-cols-3 gap-2">
                        <button type="button" wire:click="$set('settlingTenderType', 'prepaid')"
                            class="py-2 px-2.5 rounded-xl border text-center font-bold transition cursor-pointer {{ $settlingTenderType === 'prepaid' ? 'bg-amber-500 text-slate-950 border-amber-600 shadow-2xs' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100' }}">
                            <span>Prepaid Wallet</span>
                            <div class="text-[10px] font-normal {{ $hasSufficientPrepaid ? 'text-slate-800' : 'text-rose-600 font-bold' }}">
                                ₹{{ number_format($memberWalletBalancePaise / 100, 2) }}
                            </div>
                        </button>
                        <button type="button" wire:click="$set('settlingTenderType', 'cash')"
                            class="py-2 px-2.5 rounded-xl border text-center font-bold transition cursor-pointer {{ $settlingTenderType === 'cash' ? 'bg-emerald-600 text-white border-emerald-700 shadow-2xs' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100' }}">
                            <span>Cash</span>
                            <div class="text-[10px] font-normal opacity-80">Physical Drawer</div>
                        </button>
                        <button type="button" wire:click="$set('settlingTenderType', 'digital')"
                            class="py-2 px-2.5 rounded-xl border text-center font-bold transition cursor-pointer {{ $settlingTenderType === 'digital' ? 'bg-blue-600 text-white border-blue-700 shadow-2xs' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-100' }}">
                            <span>UPI / Digital</span>
                            <div class="text-[10px] font-normal opacity-80">Bank Clearing</div>
                        </button>
                    </div>
                </div>

                <!-- Settlement Action Button -->
                <div class="mt-4 flex items-center justify-between gap-3 pt-3 border-t border-slate-200 shrink-0">
                    <button wire:click="closeOutstandingDuesModal" type="button"
                        class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                        Close
                    </button>
                    <button wire:click="settleOutstandingBill" wire:loading.attr="disabled"
                        @if ($settlingTenderType === 'prepaid' && !$hasSufficientPrepaid) disabled @endif
                        class="flex-1 py-3 rounded-xl bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-500 hover:to-teal-500 text-white font-extrabold text-xs shadow-md shadow-emerald-600/20 active:scale-95 transition-all flex items-center justify-center gap-2 cursor-pointer {{ ($settlingTenderType === 'prepaid' && !$hasSufficientPrepaid) ? 'opacity-50 cursor-not-allowed' : '' }}">
                        <span wire:loading.remove wire:target="settleOutstandingBill">
                            Settle Bill & Print Receipt (₹{{ number_format($totalSettlingPayable, 2) }}) ↵
                        </span>
                        <span wire:loading wire:target="settleOutstandingBill">Settling Bill...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 9: Existing Active Running Tab Prompt -->
    <!-- ========================================== -->
    @if ($showExistingTabPromptModal && !empty($existingOpenTabsList))
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="existing-tab-prompt-title"
            @click.self="$wire.dismissExistingTabPrompt()"
            @keydown.escape.window="$wire.dismissExistingTabPrompt()">
            <div class="bg-white border-2 border-amber-500 rounded-3xl p-6 sm:p-7 max-w-lg w-full shadow-2xl relative text-slate-900 max-h-[90vh] flex flex-col">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4 shrink-0">
                    <div class="flex items-center gap-2.5">
                        <span class="w-10 h-10 rounded-2xl bg-amber-500 text-slate-950 flex items-center justify-center text-xl font-bold shadow-sm">
                            🍸
                        </span>
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-amber-700">Active Order Detected</span>
                            <h3 id="existing-tab-prompt-title" class="text-lg font-black text-slate-900 mt-0.5">
                                Resume Existing Tab?
                            </h3>
                        </div>
                    </div>
                    <button wire:click="dismissExistingTabPrompt" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer">×</button>
                </div>

                <div class="p-3.5 rounded-2xl bg-amber-50/80 border border-amber-300 text-amber-950 text-xs mb-4 shrink-0 leading-relaxed">
                    <strong>{{ $selectedMember?->person?->first_name }} {{ $selectedMember?->person?->last_name }} ({{ $selectedMember?->membership_number }})</strong> already has an active running tab parked at the counter. Would you like to resume this tab to add items to it, or start a separate new bill?
                </div>

                <!-- Tab Cards List -->
                <div class="space-y-3 overflow-y-auto pr-1 flex-1 mb-4 text-xs">
                    @foreach ($existingOpenTabsList as $tab)
                        <div class="p-4 rounded-2xl border bg-slate-50 border-amber-300/80 space-y-2">
                            <div class="flex items-start justify-between">
                                <div>
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono font-bold text-slate-900 text-sm">{{ $tab['tab_number'] }}</span>
                                        <span class="px-2 py-0.5 rounded-md bg-amber-200 text-amber-900 text-[10px] font-bold">📍 {{ $tab['table_identifier'] }}</span>
                                        @if (!empty($tab['accompanying_guest_name']))
                                            <span class="px-2 py-0.5 rounded-md bg-indigo-100 text-indigo-900 text-[10px] font-bold">👤 {{ $tab['accompanying_guest_name'] }}</span>
                                        @endif
                                    </div>
                                    <div class="text-[11px] text-slate-500 mt-0.5">
                                        Parked {{ $tab['held_time'] }} • Bearer: <strong class="text-slate-800">{{ $tab['waiter_name'] }}</strong>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <span class="text-base font-extrabold font-mono text-amber-900">₹{{ number_format($tab['net_amount'], 2) }}</span>
                                    <span class="block text-[10px] text-slate-500">{{ $tab['items_count'] }} {{ $tab['items_count'] === 1 ? 'item' : 'items' }}</span>
                                </div>
                            </div>
                            <div class="pt-2 border-t border-slate-200 text-[11px] text-slate-600">
                                <span class="font-semibold text-slate-500">Items:</span>
                                <span>{{ $tab['items_summary'] }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>

                <!-- Actions Strip -->
                <div class="mt-2 flex items-center justify-between gap-3 pt-3 border-t border-slate-200 shrink-0">
                    <button wire:click="dismissExistingTabPrompt" type="button"
                        class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                        Start Fresh Bill [Esc]
                    </button>
                    <button wire:click="resumePromptTab" type="button"
                        class="flex-1 py-3 rounded-xl bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold text-xs shadow-md shadow-amber-500/20 active:scale-95 transition-all flex items-center justify-center gap-2 cursor-pointer">
                        <span>✓ Add to Existing Tab [Enter]</span>
                        <kbd class="px-1.5 py-0.2 rounded bg-white text-slate-950 border border-amber-600 font-mono text-[10px] font-bold">↵</kbd>
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 10: Shift Activity & Summary Modal   -->
    <!-- ========================================== -->
    @if ($showShiftSummaryModal && $currentShiftDetails)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="shift-summary-dialog-title"
            @click.self="$wire.closeShiftSummaryModal()"
            @keydown.escape.window="$wire.closeShiftSummaryModal()">
            <div class="bg-white border-2 border-amber-500 rounded-3xl p-6 sm:p-7 max-w-2xl w-full shadow-2xl relative text-slate-900 max-h-[90vh] flex flex-col">
                <!-- Header -->
                <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4 shrink-0">
                    <div class="flex items-center gap-2.5">
                        <span class="w-10 h-10 rounded-2xl bg-amber-500 text-slate-950 flex items-center justify-center text-xl font-bold shadow-sm">
                            📊
                        </span>
                        <div>
                            <span class="text-[11px] uppercase font-bold tracking-wider text-amber-700">Official Cash Handover &amp; Performance</span>
                            <h3 id="shift-summary-dialog-title" class="text-lg font-black text-slate-900 mt-0.5">
                                Shift Activity &amp; Summary
                            </h3>
                            <div class="text-xs text-slate-500 flex flex-wrap items-center gap-2 mt-0.5 font-sans">
                                <span class="font-mono font-bold text-slate-800">{{ $currentShiftDetails['shift']['shift_number'] }}</span>
                                <span>•</span>
                                <span>{{ $currentShiftDetails['shift']['counter_name'] }}</span>
                                <span>•</span>
                                <span>Cashier: <strong class="text-slate-700">{{ $currentShiftDetails['shift']['cashier_name'] }}</strong></span>
                            </div>
                        </div>
                    </div>
                    <button wire:click="closeShiftSummaryModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer">×</button>
                </div>

                <!-- Scrollable Content -->
                <div class="overflow-y-auto space-y-4 pr-1 flex-1 text-xs">
                    <!-- KPI Cards Grid -->
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                        <div class="p-3 rounded-2xl bg-slate-50 border border-slate-200">
                            <span class="text-[10px] uppercase font-bold text-slate-500 block">Billed Turnover</span>
                            <span class="text-base font-extrabold font-mono text-slate-900 block mt-0.5">
                                ₹{{ number_format($currentShiftDetails['totals']['billed_turnover_paise'] / 100, 2) }}
                            </span>
                            <span class="text-[10px] text-slate-400 block">{{ $currentShiftDetails['shift']['total_bills'] }} paid bills</span>
                        </div>

                        <div class="p-3 rounded-2xl bg-emerald-50/70 border border-emerald-200">
                            <span class="text-[10px] uppercase font-bold text-emerald-800 block">Expected Cash</span>
                            <span class="text-base font-extrabold font-mono text-emerald-900 block mt-0.5">
                                ₹{{ number_format($currentShiftDetails['drawer']['expected_cash_paise'] / 100, 2) }}
                            </span>
                            <span class="text-[10px] text-emerald-700 block">Float + Cash Sales</span>
                        </div>

                        <div class="p-3 rounded-2xl bg-blue-50/70 border border-blue-200">
                            <span class="text-[10px] uppercase font-bold text-blue-800 block">UPI / Digital</span>
                            <span class="text-base font-extrabold font-mono text-blue-900 block mt-0.5">
                                ₹{{ number_format($currentShiftDetails['tenders']['digital']['amount_paise'] / 100, 2) }}
                            </span>
                            <span class="text-[10px] text-blue-700 block">{{ $currentShiftDetails['tenders']['digital']['count'] }} transactions</span>
                        </div>

                        <div class="p-3 rounded-2xl bg-amber-50/70 border border-amber-200">
                            <span class="text-[10px] uppercase font-bold text-amber-800 block">Prepaid Wallet</span>
                            <span class="text-base font-extrabold font-mono text-amber-900 block mt-0.5">
                                ₹{{ number_format($currentShiftDetails['tenders']['prepaid']['amount_paise'] / 100, 2) }}
                            </span>
                            <span class="text-[10px] text-amber-700 block">{{ $currentShiftDetails['tenders']['prepaid']['count'] }} debits</span>
                        </div>
                    </div>

                    <!-- Drawer Lifecycle & Reconciliation Box -->
                    <div class="p-3.5 rounded-2xl bg-slate-50 border border-slate-200 space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold text-slate-800 uppercase tracking-wider">Physical Cash Drawer Lifecycle</span>
                            <span class="text-[10px] font-bold px-2 py-0.5 rounded-full {{ $currentShiftDetails['drawer']['discrepancy_status'] === 'balanced' ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-amber-100 text-amber-800 border border-amber-300' }}">
                                {{ ucfirst($currentShiftDetails['drawer']['discrepancy_status']) }}
                            </span>
                        </div>
                        <div class="grid grid-cols-2 sm:grid-cols-5 gap-2 text-xs pt-1 border-t border-slate-200/80">
                            <div>
                                <span class="text-[10px] text-slate-500 block">Opening Float:</span>
                                <span class="font-mono font-bold text-slate-800">₹{{ number_format($currentShiftDetails['drawer']['opening_float_paise'] / 100, 2) }}</span>
                            </div>
                            <div>
                                <span class="text-[10px] text-slate-500 block">+ Cash Sales:</span>
                                <span class="font-mono font-bold text-emerald-700">+₹{{ number_format($currentShiftDetails['drawer']['cash_sales_paise'] / 100, 2) }}</span>
                            </div>
                            <div>
                                <span class="text-[10px] text-slate-500 block">+ Wallet Cash Top-ups:</span>
                                <span class="font-mono font-bold text-emerald-700">+₹{{ number_format($currentShiftDetails['drawer']['cash_topups_paise'] / 100, 2) }}</span>
                            </div>
                            <div>
                                <span class="text-[10px] text-slate-500 block">- Cash Drops / Safe:</span>
                                <span class="font-mono font-bold text-rose-700">-₹{{ number_format($currentShiftDetails['drawer']['cash_drops_paise'] / 100, 2) }}</span>
                            </div>
                            <div>
                                <span class="text-[10px] text-slate-500 block">- Petty-Cash Expenses:</span>
                                <span class="font-mono font-bold text-rose-700">-₹{{ number_format(($currentShiftDetails['drawer']['petty_cash_out_paise'] ?? 0) / 100, 2) }}</span>
                            </div>
                        </div>
                        @if ($currentShiftDetails['drawer']['closing_cash_counted_paise'] !== null)
                            <div class="pt-2 border-t border-slate-200 flex items-center justify-between text-xs">
                                <span class="font-semibold text-slate-600">Counted Cash at Closing:</span>
                                <span class="font-mono font-bold text-slate-900">₹{{ number_format($currentShiftDetails['drawer']['closing_cash_counted_paise'] / 100, 2) }}</span>
                            </div>
                        @endif
                    </div>

                    <!-- Department Splits & Waiter Tips -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        @php
                            $foodLabel = $currentShiftDetails['contractor_turnover']['food_section_label'] ?? 'Food Contractor';
                        @endphp
                        <div class="p-3 rounded-2xl bg-slate-50 border border-slate-200 space-y-1.5">
                            <span class="text-[10px] uppercase font-bold text-slate-500 block">{{ $foodLabel }} vs Bar Split</span>
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-slate-600">{{ $foodLabel }} Turnover:</span>
                                <span class="font-mono font-bold text-slate-900">₹{{ number_format($currentShiftDetails['contractor_turnover']['food_contractor_paise'] / 100, 2) }}</span>
                            </div>
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-slate-600">Club Bar Turnover:</span>
                                <span class="font-mono font-bold text-slate-900">₹{{ number_format($currentShiftDetails['contractor_turnover']['bar_paise'] / 100, 2) }}</span>
                            </div>
                        </div>

                        <div class="p-3 rounded-2xl bg-amber-50/60 border border-amber-200 space-y-1.5">
                            <span class="text-[10px] uppercase font-bold text-amber-800 block">Duty Gratuity &amp; Top-ups</span>
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-slate-600">Waiter &amp; Bearer Tips:</span>
                                <span class="font-mono font-bold text-amber-900">
                                    ₹{{ number_format($currentShiftDetails['tips']['total_tip_paise'] / 100, 2) }}
                                    <span class="text-[10px] font-normal text-slate-500">({{ $currentShiftDetails['tips']['count'] }})</span>
                                </span>
                            </div>
                            <div class="flex items-center justify-between text-xs">
                                <span class="text-slate-600">Member Wallet Recharges:</span>
                                <span class="font-mono font-bold text-slate-900">
                                    ₹{{ number_format($currentShiftDetails['wallet_topups']['total_amount_paise'] / 100, 2) }}
                                    <span class="text-[10px] font-normal text-slate-500">({{ $currentShiftDetails['wallet_topups']['count'] }})</span>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Itemized Recent Bills in Shift -->
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold text-slate-800">Recent Shift Bills ({{ $currentShiftDetails['bills']->count() }})</span>
                            <span class="text-[10px] text-slate-400">Chronological activity</span>
                        </div>
                        @if ($currentShiftDetails['bills']->isEmpty())
                            <div class="p-4 rounded-xl bg-slate-50 text-center text-slate-400 text-xs italic border border-slate-200">
                                No bills have been finalized during this shift yet.
                            </div>
                        @else
                            <div class="border border-slate-200 rounded-xl overflow-hidden max-h-48 overflow-y-auto">
                                <table class="w-full text-left text-xs">
                                    <thead class="bg-slate-100 text-slate-600 font-bold border-b border-slate-200 text-[10px] uppercase">
                                        <tr>
                                            <th class="p-2">Bill #</th>
                                            <th class="p-2">Customer</th>
                                            <th class="p-2">Tender</th>
                                            <th class="p-2 text-right">Net Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-slate-100 font-sans">
                                        @foreach ($currentShiftDetails['bills']->take(15) as $b)
                                            <tr class="hover:bg-slate-50">
                                                <td class="p-2 font-mono font-bold text-slate-800">{{ $b->bill_number }}</td>
                                                <td class="p-2 text-slate-700 truncate max-w-[120px]">{{ $b->customer_display_name }}</td>
                                                <td class="p-2">
                                                    @php
                                                        $tType = $b->tender_type?->value ?? ($b->tender_type ?: 'paid');
                                                    @endphp
                                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-bold uppercase {{ $tType === 'cash' ? 'bg-emerald-100 text-emerald-800' : ($tType === 'prepaid' ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800') }}">
                                                        {{ $tType }}
                                                    </span>
                                                </td>
                                                <td class="p-2 font-mono font-bold text-right text-slate-900">₹{{ number_format($b->net_amount_paise / 100, 2) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                    <!-- Itemized Petty-Cash Expenses in Shift (if any) -->
                    @if (($currentShiftDetails['expenses'] ?? collect())->isNotEmpty())
                        <div class="space-y-2">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-bold text-rose-800">Shift Petty-Cash Expenses ({{ $currentShiftDetails['expenses']->count() }})</span>
                                <span class="text-[10px] text-slate-400">Deducted from expected till cash</span>
                            </div>
                            <div class="border border-rose-200 rounded-xl overflow-hidden max-h-40 overflow-y-auto">
                                <table class="w-full text-left text-xs">
                                    <thead class="bg-rose-50/80 text-rose-900 font-bold border-b border-rose-200 text-[10px] uppercase">
                                        <tr>
                                            <th class="p-2">Voucher #</th>
                                            <th class="p-2">Payee</th>
                                            <th class="p-2">Category</th>
                                            <th class="p-2 text-right">Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-rose-100 font-sans">
                                        @foreach ($currentShiftDetails['expenses'] as $exp)
                                            <tr class="hover:bg-rose-50/40">
                                                <td class="p-2 font-mono font-bold text-slate-800">{{ $exp->expense_number }}</td>
                                                <td class="p-2 text-slate-700 truncate max-w-[140px]">{{ $exp->payee }}</td>
                                                <td class="p-2 text-slate-600 text-[11px] truncate max-w-[140px]">{{ $exp->account?->name ?? 'Operating Expense' }}</td>
                                                <td class="p-2 font-mono font-bold text-right text-rose-700">-₹{{ number_format($exp->amount_paise / 100, 2) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif

                </div>

                <!-- Footer Action Buttons -->
                <div class="mt-4 flex items-center justify-between gap-3 pt-3 border-t border-slate-200 shrink-0">
                    <button wire:click="closeShiftSummaryModal" type="button"
                        class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold focus:outline-none cursor-pointer">
                        Close [Esc]
                    </button>
                    <button wire:click="printCurrentShiftSummarySlip" type="button"
                        class="px-5 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs shadow-md shadow-slate-900/20 active:scale-95 transition-all flex items-center justify-center gap-2 cursor-pointer">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                        </svg>
                        <span>Print Handover Slip [P]</span>
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 6: Counter Petty-Cash Expense Payout -->
    <!-- ========================================== -->
    @if ($showPettyCashModal && $activeShift)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="petty-cash-dialog-title"
            @click.self="$wire.closePettyCashModal()"
            @keydown.escape.window="$wire.closePettyCashModal()">
            <div class="bg-white border border-slate-200 rounded-3xl p-6 sm:p-7 max-w-lg w-full shadow-2xl relative text-slate-900">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3 mb-4">
                    <div>
                        <span class="text-[11px] uppercase font-bold tracking-wider text-rose-700">Shift Drawer Payout &bull; GL 1010</span>
                        <h3 id="petty-cash-dialog-title" class="text-lg font-bold text-slate-900 mt-0.5">Record Petty-Cash Expense</h3>
                        <p class="text-[11px] text-slate-500 mt-0.5">
                            {{ $activeShift->counter->name }} &bull; Shift <span class="font-mono font-semibold">{{ $activeShift->shift_number }}</span>
                        </p>
                    </div>
                    <button wire:click="closePettyCashModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer"
                        aria-label="Close dialog">×</button>
                </div>

                <div class="mb-4 p-3 rounded-2xl bg-slate-50 border border-slate-200 flex items-center justify-between text-xs">
                    <div>
                        <span class="text-[10px] uppercase font-bold text-slate-500 block">Available Cash in Till Drawer</span>
                        <span class="text-[11px] text-slate-500">Maximum cash available for this payout</span>
                    </div>
                    <span class="text-base font-extrabold font-mono text-emerald-700">
                        ₹{{ number_format($activeShift->calculateExpectedCashPaise() / 100, 2) }}
                    </span>
                </div>

                @if ($errorMessage)
                    <div role="alert" class="mb-4 p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-800 font-semibold">
                        {{ $errorMessage }}
                    </div>
                @endif

                <form wire:submit.prevent="recordPettyCashExpense" class="space-y-4">
                    <div>
                        <label for="petty-cash-payee" class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Payee / Vendor <span class="text-rose-600">*</span>
                        </label>
                        <input type="text" id="petty-cash-payee" wire:model="pettyCashPayee" required autofocus
                            placeholder="e.g. Local Ice Vendor, Courier, Gas Agency"
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-sm text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        @error('pettyCashPayee')
                            <span class="text-xs text-rose-600 mt-1 block">{{ $message }}</span>
                        @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="petty-cash-amount" class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                                Cash Amount Paid (₹) <span class="text-rose-600">*</span>
                            </label>
                            <div class="relative">
                                <span class="absolute left-3.5 top-2.5 text-slate-400 font-mono font-bold text-base pointer-events-none">₹</span>
                                <input type="number" id="petty-cash-amount" step="any" min="1" wire:model="pettyCashAmount" required
                                    placeholder="0.00"
                                    class="w-full bg-slate-50 border border-slate-300 rounded-xl pl-8 pr-3 py-2.5 text-sm font-mono font-bold text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            </div>
                            @error('pettyCashAmount')
                                <span class="text-xs text-rose-600 mt-1 block">{{ $message }}</span>
                            @enderror
                        </div>

                        <div>
                            <label for="petty-cash-ref" class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                                Bill / Voucher Ref #
                            </label>
                            <input type="text" id="petty-cash-ref" wire:model="pettyCashRef"
                                placeholder="e.g. Slip #104 or Cash Memo"
                                class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 text-sm text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            @error('pettyCashRef')
                                <span class="text-xs text-rose-600 mt-1 block">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>

                    <div>
                        <label for="petty-cash-account" class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Expense Category (GL Head)
                        </label>
                        <select id="petty-cash-account" wire:model="pettyCashAccountId"
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 text-sm text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                            @foreach ($pettyCashAccounts as $acc)
                                <option value="{{ $acc->id }}">{{ $acc->name }} (#{{ $acc->code }})</option>
                            @endforeach
                        </select>
                        @error('pettyCashAccountId')
                            <span class="text-xs text-rose-600 mt-1 block">{{ $message }}</span>
                        @enderror
                    </div>

                    <div>
                        <label for="petty-cash-notes" class="block text-xs font-bold uppercase tracking-wider text-slate-700 mb-1.5">
                            Purpose / Narration
                        </label>
                        <textarea id="petty-cash-notes" wire:model="pettyCashNotes" rows="2"
                            placeholder="Reason for counter cash expense (automatically posted to shift handover & ledger)..."
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2 text-xs text-slate-900 focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none"></textarea>
                    </div>

                    <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-200">
                        <button type="button" wire:click="closePettyCashModal"
                            class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold cursor-pointer">
                            Cancel [Esc]
                        </button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="recordPettyCashExpense"
                            class="px-5 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 disabled:opacity-60 text-white font-bold text-xs shadow-md shadow-rose-600/20 cursor-pointer">
                            <span wire:loading.remove wire:target="recordPettyCashExpense">Confirm Petty-Cash Payout</span>
                            <span wire:loading wire:target="recordPettyCashExpense">Posting...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- MODAL 7: On-Demand Prepaid Wallet Recharge -->
    <!-- ========================================== -->
    @if ($showRechargeModal && $activeShift && $selectedMember)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-xs p-4 animate-fade-in"
            role="dialog" aria-modal="true" aria-labelledby="wallet-recharge-dialog-title"
            @click.self="$wire.closeRechargeModal()"
            @keydown.escape.window="$wire.closeRechargeModal()">
            <div class="bg-white border border-slate-200 rounded-3xl p-6 max-w-md w-full shadow-2xl relative text-slate-900 space-y-4">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3">
                    <div>
                        <span class="text-[11px] uppercase font-bold tracking-wider text-emerald-700">Prepaid Account Top-Up</span>
                        <h3 id="wallet-recharge-dialog-title" class="text-lg font-bold text-slate-900 mt-0.5">
                            {{ $selectedMember->person->first_name }} {{ $selectedMember->person->last_name }}
                        </h3>
                        <p class="text-[11px] text-slate-500 font-mono">
                            {{ $selectedMember->membership_number }} &bull; Current Balance: <strong class="text-amber-800">₹{{ number_format($memberWalletBalancePaise / 100, 2) }}</strong>
                        </p>
                    </div>
                    <button wire:click="closeRechargeModal" type="button"
                        class="text-slate-400 hover:text-slate-700 text-xl font-bold px-2 py-1 focus:outline-none cursor-pointer"
                        aria-label="Close dialog">×</button>
                </div>

                <!-- Quick amount buttons -->
                <div class="grid grid-cols-4 gap-2">
                    <button type="button" wire:click="$set('rechargeAmount', 500)"
                        class="py-1.5 rounded-xl text-xs font-mono font-bold transition-all cursor-pointer {{ $rechargeAmount == 500 ? 'bg-amber-500 text-slate-950 font-bold' : 'bg-slate-50 hover:bg-slate-100 text-slate-700 border border-slate-200' }}">₹500</button>
                    <button type="button" wire:click="$set('rechargeAmount', 1000)"
                        class="py-1.5 rounded-xl text-xs font-mono font-bold transition-all cursor-pointer {{ $rechargeAmount == 1000 ? 'bg-amber-500 text-slate-950 font-bold' : 'bg-slate-50 hover:bg-slate-100 text-slate-700 border border-slate-200' }}">₹1,000</button>
                    <button type="button" wire:click="$set('rechargeAmount', 2000)"
                        class="py-1.5 rounded-xl text-xs font-mono font-bold transition-all cursor-pointer {{ $rechargeAmount == 2000 ? 'bg-amber-500 text-slate-950 font-bold' : 'bg-slate-50 hover:bg-slate-100 text-slate-700 border border-slate-200' }}">₹2,000</button>
                    <button type="button" wire:click="$set('rechargeAmount', 5000)"
                        class="py-1.5 rounded-xl text-xs font-mono font-bold transition-all cursor-pointer {{ $rechargeAmount == 5000 ? 'bg-amber-500 text-slate-950 font-bold' : 'bg-slate-50 hover:bg-slate-100 text-slate-700 border border-slate-200' }}">₹5,000</button>
                </div>

                <div class="space-y-3">
                    <div>
                        <label for="modal-recharge-amount" class="block text-xs font-semibold text-slate-700 mb-1">Recharge Amount (₹)</label>
                        <input type="number" id="modal-recharge-amount" step="50" wire:model="rechargeAmount" autofocus
                            class="w-full bg-slate-50 border border-slate-300 rounded-xl px-4 py-2 text-slate-900 font-mono font-bold focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <label
                            class="flex items-center space-x-2 p-2.5 rounded-xl border {{ $rechargeTender === 'cash' ? 'bg-amber-50 border-amber-300 text-amber-900' : 'bg-slate-50 border-slate-200 text-slate-600' }} cursor-pointer">
                            <input type="radio" value="cash" wire:model.live="rechargeTender" class="text-amber-500">
                            <span class="text-xs font-semibold">Cash Payment</span>
                        </label>
                        <label
                            class="flex items-center space-x-2 p-2.5 rounded-xl border {{ $rechargeTender === 'digital' ? 'bg-amber-50 border-amber-300 text-amber-900' : 'bg-slate-50 border-slate-200 text-slate-600' }} cursor-pointer">
                            <input type="radio" value="digital" wire:model.live="rechargeTender" class="text-amber-500">
                            <span class="text-xs font-semibold">UPI / Card</span>
                        </label>
                    </div>

                    @if ($rechargeTender === 'digital')
                        <div>
                            <input type="text" wire:model="rechargeRef" placeholder="UPI Reference / UTR Number..."
                                class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-1.5 text-xs text-slate-900 placeholder-slate-400 font-mono focus:bg-white focus:ring-2 focus:ring-amber-500 focus:outline-none">
                        </div>
                    @endif

                    <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
                        <button type="button" wire:click="closeRechargeModal"
                            class="px-4 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold cursor-pointer">
                            Cancel [Esc]
                        </button>
                        <button wire:click="rechargeWallet" wire:loading.attr="disabled" wire:target="rechargeWallet" type="button"
                            class="flex-1 py-2.5 px-4 rounded-xl bg-gradient-to-r from-emerald-500 to-teal-500 hover:from-emerald-400 hover:to-teal-400 text-slate-950 font-bold text-sm shadow-md shadow-emerald-500/20 active:scale-98 transition-all flex items-center justify-center space-x-2 cursor-pointer">
                            <span>Confirm Recharge &amp; Issue Receipt</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <!-- ========================================== -->
    <!-- DOCKED CONTEXTUAL BOTTOM SHORTCUT BAR -->
    <!-- ========================================== -->
    <footer
        class="fixed bottom-0 left-0 right-0 z-40 bg-white/95 backdrop-blur-md border-t border-slate-200/90 shadow-lg px-3 sm:px-5 lg:px-6 py-1.5 print:hidden no-print">
        <div class="max-w-[1520px] mx-auto flex flex-wrap items-center justify-between gap-2 text-xs">
            <!-- Left Side: Shift Status Telemetry & Branding -->
            <div class="flex flex-wrap items-center gap-2 text-slate-700">
                @if ($activeShift)
                    <span
                        class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-800 border border-emerald-200 text-[11px] font-bold">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span>ONLINE</span>
                    </span>
                    <span class="font-bold text-slate-900">{{ $activeShift->counter->name }}</span>
                    <span class="font-mono text-[11px] text-slate-500 bg-slate-100 px-2 py-0.5 rounded-md border border-slate-200">{{ $activeShift->shift_number }}</span>
                    <span class="inline-flex items-center gap-1 text-xs bg-amber-50/70 text-amber-950 border border-amber-200/80 px-2.5 py-0.5 rounded-lg">
                        <span class="text-slate-600 font-medium">Expected Cash:</span>
                        <strong class="font-mono font-extrabold text-amber-900">₹{{ number_format($activeShift->calculateExpectedCashPaise() / 100, 2) }}</strong>
                    </span>
                    <span class="hidden xl:inline-flex items-center gap-1 text-[11px] text-slate-400 border-l border-slate-200 pl-2">
                        <span>Powered by</span>
                        <a href="https://www.skysysonline.com/" target="_blank" rel="noopener noreferrer" class="font-bold text-amber-600 hover:text-amber-700 hover:underline transition-colors">Skysys</a>
                    </span>
                @else
                    <span
                        class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-300 text-[11px] font-semibold">
                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                        <span>SHIFT CLOSED</span>
                    </span>
                    <span class="text-slate-500 text-xs font-sans hidden sm:inline">Enter opening cash above to begin
                        counter billing</span>
                    <span class="hidden lg:inline-flex items-center gap-1 text-[11px] text-slate-400 font-sans border-l border-slate-200 pl-2">
                        <span>Powered by</span>
                        <a href="https://www.skysysonline.com/" target="_blank" rel="noopener noreferrer" class="font-bold text-amber-600 hover:text-amber-700 hover:underline transition-colors">Skysys</a>
                    </span>
                @endif
            </div>

            <!-- Right Side: Contextual Shortcut Keycaps -->
            <div class="flex items-center flex-wrap gap-1.5 sm:gap-2">
                @if ($errorMessage)
                    <!-- Context: Error Alert Dialog Active -->
                    <span class="inline-flex items-center gap-1.5 text-xs text-rose-700 font-sans font-semibold">
                        <span class="w-2 h-2 rounded-full bg-rose-500 animate-pulse"></span>
                        <span>Alert:</span>
                    </span>
                    <button type="button" wire:click="$set('errorMessage', null)"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs shadow-xs cursor-pointer">
                        <kbd class="px-1.5 py-0.2 rounded bg-rose-900 text-white font-mono shadow-2xs">↵ Enter / Esc</kbd>
                        <span>Dismiss</span>
                    </button>
                @elseif (!$activeShift)
                    <!-- Context: Shift Closed -->
                    <span class="inline-flex items-center gap-1.5 text-xs text-slate-500 font-sans">
                        <span>Press</span>
                        <kbd
                            class="px-1.5 py-0.5 rounded bg-white text-slate-900 border border-slate-300 font-mono text-[10px] shadow-2xs font-bold">↵
                            Enter</kbd>
                        <span>to Open Shift</span>
                    </span>
                @elseif ($showReceiptModal)
                    <!-- Context: Receipt Modal -->
                    <span class="text-[11px] text-slate-500 font-sans mr-1 hidden sm:inline">Receipt:</span>
                    <button type="button" onclick="window.print()"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-slate-800 text-white border border-slate-700 shadow-2xs">P</kbd>
                        <span>Print</span>
                    </button>
                    <button type="button" wire:click="closeReceiptModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold text-xs border border-slate-300 cursor-pointer">
                        <kbd class="px-1.5 py-0.2 rounded bg-white text-slate-900 border border-slate-300 shadow-2xs">Enter
                            / Esc</kbd>
                        <span>Next Customer</span>
                    </button>

                @elseif ($showRechargeModal)
                    <!-- Context: Wallet Recharge Modal -->
                    <span class="text-[11px] text-emerald-800 font-sans font-semibold mr-1 hidden sm:inline">Top-Up:</span>
                    <button type="button" wire:click="closeRechargeModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 text-xs cursor-pointer">
                        <kbd class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Cancel</span>
                    </button>

                @elseif ($showPaymentConfirmModal)
                    <!-- Context: Payment Confirmation Modal -->
                    <span
                        class="text-[11px] text-amber-800 font-sans font-semibold mr-1 hidden sm:inline">Authorization:</span>
                    <button type="button" wire:click="confirmCheckout"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-400 text-slate-950 font-bold text-xs border border-amber-600 shadow-xs cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-950 border border-amber-600 font-mono shadow-2xs">Enter
                            ↵</kbd>
                        <span>Confirm Settle</span>
                    </button>
                    <button type="button" wire:click="closePaymentConfirmModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 text-xs cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Cancel</span>
                    </button>

                @elseif ($showHoldTabModal)
                    <!-- Context: Hold Tab Modal -->
                    <span class="text-[11px] text-amber-800 font-sans font-semibold mr-1 hidden sm:inline">Hold Tab:</span>
                    <button type="button" wire:click="holdCurrentCart"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-400 text-slate-950 font-bold text-xs border border-amber-600 shadow-xs cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-950 border border-amber-600 font-mono shadow-2xs">Enter
                            ↵</kbd>
                        <span>Confirm Hold</span>
                    </button>
                    <button type="button" wire:click="closeHoldTabModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 text-xs cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Cancel</span>
                    </button>

                @elseif ($showHeldTabsListModal)
                    <!-- Context: Held Tabs Manager Modal -->
                    <span class="text-[11px] text-amber-800 font-sans font-semibold mr-1 hidden sm:inline">Tabs
                        Manager:</span>
                    <button type="button" wire:click="closeHeldTabsListModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 text-xs cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Close</span>
                    </button>

                @elseif ($showUnsettledWalkoutModal)
                    <!-- Context: Unsettled Walkout Recording Modal -->
                    <span class="text-[11px] text-rose-800 font-sans font-semibold mr-1 hidden sm:inline">Walk-Out Record:</span>
                    <button type="button" wire:click="closeUnsettledWalkoutModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 text-xs cursor-pointer">
                        <kbd class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Cancel</span>
                    </button>

                @elseif ($showOutstandingDuesModal && !empty($outstandingBillsList))
                    <!-- Context: Outstanding Walk-Out Dues Modal -->
                    <span class="text-[11px] text-rose-800 font-sans font-semibold mr-1 hidden sm:inline">Outstanding Dues:</span>
                    <button type="button" wire:click="closeOutstandingDuesModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 text-xs cursor-pointer">
                        <kbd class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Close</span>
                    </button>

                @elseif ($showExistingTabPromptModal)
                    <!-- Context: Existing Running Tab Detected Prompt -->
                    <span class="text-[11px] text-amber-800 font-sans font-semibold mr-1 hidden sm:inline">Active Tab:</span>
                    <button type="button" wire:click="resumePromptTab"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-500 hover:bg-amber-400 text-slate-950 font-bold text-xs border border-amber-600 shadow-xs cursor-pointer">
                        <kbd class="px-1.5 py-0.2 rounded bg-white text-slate-950 border border-amber-600 font-mono shadow-2xs">Enter ↵</kbd>
                        <span>Add to Existing Tab</span>
                    </button>
                    <button type="button" wire:click="dismissExistingTabPrompt"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 text-xs cursor-pointer">
                        <kbd class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Start Fresh Bill</span>
                    </button>

                @elseif ($showServingModal)
                    <!-- Context: Serving Selection Modal -->
                    <span class="text-[11px] text-amber-800 font-sans font-semibold mr-1 hidden sm:inline">Unit:</span>
                    <span
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-50 text-slate-700 border border-slate-200">
                        <kbd class="px-1 py-0.2 rounded bg-white text-amber-800 border border-slate-300 font-bold">1</kbd>
                        <kbd class="px-1 py-0.2 rounded bg-white text-amber-800 border border-slate-300 font-bold">2</kbd>
                        <kbd class="px-1 py-0.2 rounded bg-white text-amber-800 border border-slate-300 font-bold">3</kbd>
                        <span>Select Serving</span>
                    </span>
                    <span
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-50 text-slate-700 border border-slate-200 hidden sm:inline-flex">
                        <kbd class="px-1 py-0.2 rounded bg-white text-slate-700 border border-slate-300">↑ ↓</kbd>
                        <kbd class="px-1 py-0.2 rounded bg-white text-slate-700 border border-slate-300">Enter</kbd>
                    </span>
                    <button type="button" wire:click="closeServingModal"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Cancel</span>
                    </button>

                @elseif (!empty($itemSearchResults))
                    <!-- Context: Item Autocomplete Active -->
                    <span
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-50 text-slate-700 border border-slate-200">
                        <kbd class="px-1 py-0.2 rounded bg-white text-slate-700 border border-slate-300">↑ ↓</kbd>
                        <span>Navigate</span>
                    </span>
                    <button type="button" wire:click="selectHighlightedItem"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 font-bold cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-amber-800 border border-amber-300 shadow-2xs">Enter</kbd>
                        <span>Add to Bill</span>
                    </button>
                    <button type="button" wire:click="$set('itemSearchResults', []); $set('itemSearch', '');"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Close</span>
                    </button>

                @elseif (!empty($customerSearchResults))
                    <!-- Context: Customer Autocomplete Active -->
                    <span
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-50 text-slate-700 border border-slate-200">
                        <kbd class="px-1 py-0.2 rounded bg-white text-slate-700 border border-slate-300">↑ ↓</kbd>
                        <span>Navigate</span>
                    </span>
                    <button type="button" wire:click="selectHighlightedCustomer"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 font-bold cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-amber-800 border border-amber-300 shadow-2xs">Enter</kbd>
                        <span>Select Member</span>
                    </button>
                    <button type="button" wire:click="$set('customerSearchResults', [])"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 border border-slate-300 cursor-pointer">
                        <kbd
                            class="px-1.5 py-0.2 rounded bg-white text-slate-700 border border-slate-300 shadow-2xs">Esc</kbd>
                        <span>Close</span>
                    </button>

                @else
                    <!-- Context: Active Shift Actions Toolbar -->
                    <div role="toolbar" aria-label="Counter shift actions" class="flex flex-wrap items-center gap-1.5">
                        @if ($this->canRecordPettyCash())
                            <button type="button" wire:click="openPettyCashModal"
                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-800 border border-rose-200 text-xs font-bold transition-colors cursor-pointer"
                                title="Record petty-cash expense paid from active shift till">
                                <span>💸 Petty Cash</span>
                            </button>
                        @endif
                        <button type="button" wire:click="openShiftSummaryModal"
                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-300 text-xs font-bold transition-colors cursor-pointer"
                            title="View Shift Activity & Summary">
                            <span>📊 Shift Summary</span>
                        </button>
                        <button type="button" wire:click="openCloseShiftModal"
                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-rose-50 hover:text-rose-700 text-slate-700 border border-slate-300 hover:border-rose-300 text-xs font-bold transition-colors cursor-pointer"
                            title="Reconcile and close counter shift">
                            <span>Close Shift</span>
                        </button>
                    </div>
                @endif
            </div>
        </div>
    </footer>

    <x-card-scanner-listener wireMethod="scanCardToken" minLength="6" maxIntervalMs="45" cooldownMs="1500" />

</div>