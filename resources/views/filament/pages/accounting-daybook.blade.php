<x-filament-panels::page>
    <div class="space-y-5">
        <!-- Navigation Tabs -->
        <div class="bg-white rounded-2xl border border-slate-200 p-2 flex flex-wrap items-center gap-2 print:hidden">
            <button type="button" wire:click="switchTab('daybook')"
                class="px-4 py-2 rounded-xl text-xs font-extrabold cursor-pointer {{ $activeTab === 'daybook' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}">
                📒 Daybook Ledger
            </button>

            @if ($this->canManageDaybook())
                <button type="button" wire:click="switchTab('receipt')"
                    class="px-4 py-2 rounded-xl text-xs font-extrabold cursor-pointer {{ $activeTab === 'receipt' ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-emerald-50' }}">
                    + Receipt Voucher (RV)
                </button>
                <button type="button" wire:click="switchTab('payment')"
                    class="px-4 py-2 rounded-xl text-xs font-extrabold cursor-pointer {{ $activeTab === 'payment' ? 'bg-rose-600 text-white' : 'text-slate-600 hover:bg-rose-50' }}">
                    − Payment Voucher (PV)
                </button>
                <button type="button" wire:click="switchTab('contra')"
                    class="px-4 py-2 rounded-xl text-xs font-extrabold cursor-pointer {{ $activeTab === 'contra' ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-indigo-50' }}">
                    ⇄ Contra (Cash / Bank)
                </button>
                <button type="button" wire:click="switchTab('journal')"
                    class="px-4 py-2 rounded-xl text-xs font-extrabold cursor-pointer {{ $activeTab === 'journal' ? 'bg-amber-500 text-slate-950' : 'text-slate-600 hover:bg-amber-50' }}">
                    ⚖️ Journal Voucher (JV)
                </button>
            @endif
        </div>

        @if ($activeTab === 'daybook')
            <!-- Filters & Summary -->
            <div class="bg-white rounded-2xl border border-slate-200 p-4 space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 text-xs">
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">From Date</label>
                        <input type="date" wire:model="startDate" wire:change="refreshDaybook" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">To Date</label>
                        <input type="date" wire:model="endDate" wire:change="refreshDaybook" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Voucher / Source Filter</label>
                        <select wire:model="sourceFilter" wire:change="refreshDaybook" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            <option value="all">All Club Ledger Entries</option>
                            <option value="vouchers_only">Daybook Vouchers Only (RV/PV/CV/JV)</option>
                            <option value="bill">Counter Sales Bills</option>
                            <option value="recharge">Wallet Recharges</option>
                            <option value="expense">Expenses</option>
                            <option value="room_checkout">Room Checkouts</option>
                            <option value="bank_deposit">Bank Deposits</option>
                            <option value="contractor_settlement">Food Contractor Settlements</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Filter GL Account</label>
                        <select wire:model="accountFilter" wire:change="refreshDaybook" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            <option value="">All Accounts</option>
                            @foreach ($this->accounts as $acct)
                                <option value="{{ $acct->id }}">{{ $acct->code }} — {{ $acct->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-slate-600 mb-1">Search Journal / Narration</label>
                        <input type="text" wire:model.live.debounce.300ms="searchQuery" wire:keyup="refreshDaybook" placeholder="JNL-, RV-, electricity..."
                            class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                </div>

                @php $sum = $daybookData['summary'] ?? []; @endphp
                <div class="grid grid-cols-3 gap-3 text-xs pt-2 border-t border-slate-100">
                    <div class="p-3 rounded-xl bg-slate-50 border border-slate-200">
                        <div class="text-[10px] font-bold uppercase text-slate-500">Entries in Period</div>
                        <div class="text-lg font-black text-slate-900">{{ $sum['total_entries'] ?? 0 }}</div>
                    </div>
                    <div class="p-3 rounded-xl bg-emerald-50 border border-emerald-200">
                        <div class="text-[10px] font-bold uppercase text-emerald-700">Total Posted Volume</div>
                        <div class="text-lg font-black font-mono text-emerald-950">₹{{ number_format(($sum['total_volume_paise'] ?? 0) / 100, 2) }}</div>
                    </div>
                    <div class="p-3 rounded-xl bg-indigo-50 border border-indigo-200">
                        <div class="text-[10px] font-bold uppercase text-indigo-700">Daybook Vouchers</div>
                        <div class="text-lg font-black text-indigo-950">{{ $sum['vouchers_count'] ?? 0 }}</div>
                    </div>
                </div>
            </div>

            <!-- Chronological Entries Table -->
            <div class="bg-white rounded-2xl border border-slate-200 overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[11px] uppercase font-bold text-slate-600">
                            <tr>
                                <th class="px-4 py-3">Date</th>
                                <th class="px-4 py-3">Voucher / Journal #</th>
                                <th class="px-4 py-3">Type</th>
                                <th class="px-4 py-3">Particulars &amp; Narration</th>
                                <th class="px-4 py-3 text-right">Amount (₹)</th>
                                <th class="px-4 py-3 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($daybookData['entries'] ?? [] as $entry)
                                <tr class="{{ $entry['is_reversed'] ? 'bg-rose-50/40' : ($entry['is_reversal_entry'] ? 'bg-amber-50/40' : 'hover:bg-slate-50') }}">
                                    <td class="px-4 py-3 font-mono whitespace-nowrap">{{ $entry['business_date'] }}</td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <div class="font-mono font-bold text-slate-900">{{ $entry['voucher_number'] ?: $entry['journal_number'] }}</div>
                                        @if ($entry['voucher_number'])
                                            <div class="text-[10px] font-mono text-slate-500">{{ $entry['journal_number'] }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-slate-100 text-slate-700">{{ $entry['source_label'] }}</span>
                                        @if ($entry['is_reversed'])
                                            <span class="ml-1 px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-rose-100 text-rose-700">Reversed ({{ $entry['reversed_by_number'] }})</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-semibold text-slate-900 {{ $entry['is_reversed'] ? 'line-through text-slate-400' : '' }}">{{ $entry['description'] }}</div>
                                        <div class="text-[10px] text-slate-500">
                                            @if ($entry['party_name']) Party: {{ $entry['party_name'] }} • @endif
                                            @if ($entry['reference_number']) Ref: {{ $entry['reference_number'] }} • @endif
                                            By: {{ $entry['posted_by'] }}
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono font-extrabold text-slate-900 whitespace-nowrap">
                                        ₹{{ number_format($entry['amount_paise'] / 100, 2) }}
                                    </td>
                                    <td class="px-4 py-3 text-right whitespace-nowrap space-x-1.5">
                                        <button type="button" wire:click="toggleExpand({{ $entry['journal_id'] }})"
                                            class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[11px] cursor-pointer">
                                            Lines
                                        </button>
                                        <button type="button" wire:click="openPrintVoucher({{ $entry['journal_id'] }})"
                                            class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-[11px] cursor-pointer">
                                            Print
                                        </button>
                                        @if ($entry['can_reverse'] && $this->canReverseEntries())
                                            <button type="button" wire:click="openReverseModal({{ $entry['journal_id'] }}, {{ $entry['voucher_id'] ?? 'null' }}, @js($entry['voucher_number'] ?: $entry['journal_number']))"
                                                class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold text-[11px] cursor-pointer">
                                                ↩ Reverse
                                            </button>
                                        @endif
                                    </td>
                                </tr>
                                @if ($expandedJournalId === $entry['journal_id'])
                                    <tr class="bg-slate-50">
                                        <td colspan="6" class="px-6 py-3">
                                            <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
                                                <table class="w-full text-[11px]">
                                                    <thead class="bg-slate-100 text-slate-600 font-bold">
                                                        <tr>
                                                            <th class="px-3 py-1.5 text-left">GL Account</th>
                                                            <th class="px-3 py-1.5 text-left">Narration</th>
                                                            <th class="px-3 py-1.5 text-right">Debit (₹)</th>
                                                            <th class="px-3 py-1.5 text-right">Credit (₹)</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-slate-100">
                                                        @foreach ($entry['lines'] as $l)
                                                            <tr>
                                                                <td class="px-3 py-1.5 font-mono font-bold">{{ $l['account_code'] }} — {{ $l['account_name'] }}</td>
                                                                <td class="px-3 py-1.5 text-slate-600">{{ $l['narration'] }}</td>
                                                                <td class="px-3 py-1.5 text-right font-mono">{{ $l['debit_paise'] > 0 ? number_format($l['debit_paise'] / 100, 2) : '—' }}</td>
                                                                <td class="px-3 py-1.5 text-right font-mono">{{ $l['credit_paise'] > 0 ? number_format($l['credit_paise'] / 100, 2) : '—' }}</td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </td>
                                    </tr>
                                @endif
                            @empty
                                <tr>
                                    <td colspan="6" class="px-4 py-8 text-center text-slate-500">No ledger entries found for the selected filter criteria.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @elseif (in_array($activeTab, ['receipt', 'payment'], true))
            <!-- Receipt / Payment Voucher Form -->
            @php $isReceipt = $activeTab === 'receipt'; @endphp
            <div class="bg-white rounded-2xl border border-slate-200 p-6 space-y-4">
                <div>
                    <h2 class="text-base font-extrabold text-slate-900">{{ $isReceipt ? 'Post Receipt Voucher (Non-POS Income / Deposit)' : 'Post Payment Voucher (Direct Payout / Vendor Settlement)' }}</h2>
                    <p class="text-xs text-slate-500">{{ $isReceipt ? 'Credits chosen GL head(s) and debits Cash or selected Club Bank Account.' : 'Debits chosen GL expense/liability head(s) and credits Cash or selected Club Bank Account.' }}</p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Voucher Date</label>
                        <input type="date" wire:model="voucherDate" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">{{ $isReceipt ? 'Received Into' : 'Paid From' }}</label>
                        <select wire:model.live="paymentMode" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            <option value="cash">Cash in Hand (1010)</option>
                            <option value="bank">Bank Transfer / NEFT / RTGS</option>
                            <option value="upi">UPI Bank Settlement</option>
                            <option value="cheque">Cheque</option>
                        </select>
                    </div>
                    @if ($paymentMode !== 'cash')
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">Bank Account</label>
                            <select wire:model="bankAccountId" class="w-full rounded-xl border-slate-300 text-xs py-2">
                                @foreach ($this->bankAccounts as $bank)
                                    <option value="{{ $bank->id }}">{{ $bank->bank_name }} — {{ $bank->account_name }} (₹{{ number_format($bank->current_balance_paise / 100, 2) }})</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">{{ $isReceipt ? 'Received From (Party)' : 'Paid To (Payee / Vendor)' }}</label>
                        <input type="text" wire:model="partyName" placeholder="e.g. SBI FD Interest / KSEB" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Cheque / UTR / Ref #</label>
                        <input type="text" wire:model="referenceNumber" placeholder="Optional reference" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block font-bold text-slate-700 mb-1">Primary Narration *</label>
                        <input type="text" wire:model="narration" placeholder="Clear description for ledger audit..." class="w-full rounded-xl border-slate-300 text-xs py-2">
                        @error('narration') <span class="text-rose-600 text-[11px]">{{ $message }}</span> @enderror
                    </div>
                </div>

                <div class="space-y-2 pt-2 border-t border-slate-100 text-xs">
                    <div class="flex items-center justify-between">
                        <span class="font-extrabold uppercase tracking-wider text-slate-600">{{ $isReceipt ? 'Credit GL Account Lines' : 'Debit GL Account Lines' }}</span>
                        <button type="button" wire:click="addVoucherLine" class="px-3 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-slate-700 cursor-pointer">+ Add Row</button>
                    </div>
                    @foreach ($voucherLines as $idx => $line)
                        <div class="grid grid-cols-12 gap-2 items-center">
                            <div class="col-span-5">
                                <select wire:model="voucherLines.{{ $idx }}.account_code" class="w-full rounded-xl border-slate-300 text-xs py-2">
                                    @foreach ($this->accounts as $acct)
                                        <option value="{{ $acct->code }}">{{ $acct->code }} — {{ $acct->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-span-3">
                                <input type="number" step="0.01" min="0.01" wire:model="voucherLines.{{ $idx }}.amount_rupees" placeholder="Amount (₹)" class="w-full rounded-xl border-slate-300 text-xs py-2 font-mono font-bold">
                            </div>
                            <div class="col-span-3">
                                <input type="text" wire:model="voucherLines.{{ $idx }}.narration" placeholder="Line remark" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            </div>
                            <div class="col-span-1 text-right">
                                <button type="button" wire:click="removeVoucherLine({{ $idx }})" class="text-rose-600 font-bold px-2 cursor-pointer">✕</button>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="flex justify-end pt-3 border-t border-slate-100">
                    <button type="button" wire:click="submitReceiptOrPayment('{{ $activeTab }}')"
                        class="px-5 py-2.5 rounded-xl {{ $isReceipt ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-rose-600 hover:bg-rose-700' }} text-white font-extrabold text-xs cursor-pointer">
                        Post {{ $isReceipt ? 'Receipt' : 'Payment' }} Voucher →
                    </button>
                </div>
            </div>
        @elseif ($activeTab === 'contra')
            <!-- Contra Voucher Form -->
            <div class="bg-white rounded-2xl border border-slate-200 p-6 space-y-4 text-xs">
                <div>
                    <h2 class="text-base font-extrabold text-slate-900">Contra Voucher (Cash &amp; Bank Fund Transfers)</h2>
                    <p class="text-xs text-slate-500">Deposits cash to bank, records bank cash withdrawals, or transfers between two club bank accounts.</p>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Contra Date</label>
                        <input type="date" wire:model="voucherDate" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Transfer Direction</label>
                        <select wire:model.live="contraDirection" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            <option value="cash_to_bank">Cash Deposit → Bank Account</option>
                            <option value="bank_to_cash">Bank Withdrawal → Cash in Hand</option>
                            <option value="bank_to_bank">Inter-Bank Transfer</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Amount (₹)</label>
                        <input type="number" step="0.01" min="0.01" wire:model="contraAmountRupees" class="w-full rounded-xl border-slate-300 text-xs py-2 font-mono font-bold">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">{{ $contraDirection === 'bank_to_bank' ? 'From Source Bank' : ($contraDirection === 'cash_to_bank' ? 'Into Bank Account' : 'From Bank Account') }}</label>
                        <select wire:model="contraFromBankId" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            @foreach ($this->bankAccounts as $bank)
                                <option value="{{ $bank->id }}">{{ $bank->bank_name }} — {{ $bank->account_name }} (₹{{ number_format($bank->current_balance_paise / 100, 2) }})</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($contraDirection === 'bank_to_bank')
                        <div>
                            <label class="block font-bold text-slate-700 mb-1">To Destination Bank</label>
                            <select wire:model="contraToBankId" class="w-full rounded-xl border-slate-300 text-xs py-2">
                                <option value="">Select destination bank...</option>
                                @foreach ($this->bankAccounts as $bank)
                                    <option value="{{ $bank->id }}">{{ $bank->bank_name }} — {{ $bank->account_name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Reference / Challan #</label>
                        <input type="text" wire:model="contraReference" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block font-bold text-slate-700 mb-1">Narration</label>
                        <input type="text" wire:model="contraNarration" placeholder="Optional contra remarks" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                </div>
                <div class="flex justify-end pt-3 border-t border-slate-100">
                    <button type="button" wire:click="submitContraVoucher" class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-extrabold text-xs cursor-pointer">
                        Post Contra Voucher →
                    </button>
                </div>
            </div>
        @elseif ($activeTab === 'journal')
            <!-- Journal Voucher Form -->
            @php
                $jvDr = collect($journalLines)->sum(fn ($l) => (float) ($l['debit_rupees'] ?? 0));
                $jvCr = collect($journalLines)->sum(fn ($l) => (float) ($l['credit_rupees'] ?? 0));
            @endphp
            <div class="bg-white rounded-2xl border border-slate-200 p-6 space-y-4 text-xs">
                <div>
                    <h2 class="text-base font-extrabold text-slate-900">Journal Voucher (Adjustments, Provisions &amp; Accruals)</h2>
                    <p class="text-xs text-slate-500">Debits and Credits must match strictly before posting.</p>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Journal Date</label>
                        <input type="date" wire:model="voucherDate" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block font-bold text-slate-700 mb-1">Narration *</label>
                        <input type="text" wire:model="narration" placeholder="e.g. Month-end TDS provision / Prepaid insurance adjustment" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                </div>

                <div class="space-y-2 pt-2 border-t border-slate-100">
                    <div class="flex items-center justify-between">
                        <span class="font-extrabold uppercase text-slate-600">Double-Entry Lines</span>
                        <button type="button" wire:click="addJournalLine" class="px-3 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-slate-700 cursor-pointer">+ Add Row</button>
                    </div>
                    @foreach ($journalLines as $idx => $line)
                        <div class="grid grid-cols-12 gap-2 items-center">
                            <div class="col-span-5">
                                <select wire:model="journalLines.{{ $idx }}.account_code" class="w-full rounded-xl border-slate-300 text-xs py-2">
                                    @foreach ($this->accounts as $acct)
                                        <option value="{{ $acct->code }}">{{ $acct->code }} — {{ $acct->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-span-2">
                                <input type="number" step="0.01" min="0" wire:model.live="journalLines.{{ $idx }}.debit_rupees" placeholder="Debit ₹" class="w-full rounded-xl border-slate-300 text-xs py-2 font-mono font-bold">
                            </div>
                            <div class="col-span-2">
                                <input type="number" step="0.01" min="0" wire:model.live="journalLines.{{ $idx }}.credit_rupees" placeholder="Credit ₹" class="w-full rounded-xl border-slate-300 text-xs py-2 font-mono font-bold">
                            </div>
                            <div class="col-span-2">
                                <input type="text" wire:model="journalLines.{{ $idx }}.narration" placeholder="Line note" class="w-full rounded-xl border-slate-300 text-xs py-2">
                            </div>
                            <div class="col-span-1 text-right">
                                <button type="button" wire:click="removeJournalLine({{ $idx }})" class="text-rose-600 font-bold px-2 cursor-pointer">✕</button>
                            </div>
                        </div>
                    @endforeach
                    <div class="flex justify-between pt-2 text-xs font-mono font-bold">
                        <span>Total Debits: ₹{{ number_format($jvDr, 2) }}</span>
                        <span class="{{ round($jvDr, 2) === round($jvCr, 2) && $jvDr > 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                            Total Credits: ₹{{ number_format($jvCr, 2) }}
                        </span>
                    </div>
                </div>

                <div class="flex justify-end pt-3 border-t border-slate-100">
                    <button type="button" wire:click="submitJournalVoucher" class="px-5 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-extrabold text-xs cursor-pointer">
                        Post Journal Voucher →
                    </button>
                </div>
            </div>
        @endif
    </div>

    <!-- Safe Mistake Recovery Modal -->
    @if ($showReverseModal)
        <div class="fixed inset-0 z-50 bg-slate-900/60 flex items-center justify-center p-4" role="dialog" aria-modal="true">
            <div class="bg-white rounded-3xl max-w-md w-full p-6 space-y-4 shadow-2xl border border-slate-200 text-xs">
                <div class="flex items-start justify-between border-b border-slate-100 pb-3">
                    <div>
                        <div class="text-[10px] font-black uppercase text-rose-600">Audit-Safe Mistake Recovery</div>
                        <h3 class="text-base font-extrabold text-slate-900">Reverse Entry {{ $reversingLabel }}</h3>
                    </div>
                    <button type="button" wire:click="$set('showReverseModal', false)" class="text-slate-400 hover:text-slate-700 text-xl font-bold">&times;</button>
                </div>
                <p class="text-slate-600">Posted accounting entries are never edited or deleted. Reversing creates a linked contra-sign entry keeping your audit trail &amp; Tally books 100% intact.</p>
                <div class="space-y-3">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Reversal Posting Date (Must be an open period)</label>
                        <input type="date" wire:model="reversalDate" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Reason for Reversal *</label>
                        <input type="text" wire:model="reversalReason" placeholder="e.g. Wrong GL head selected / duplicate entry" class="w-full rounded-xl border-slate-300 text-xs py-2">
                    </div>
                </div>
                <div class="flex flex-wrap justify-end gap-2 pt-2 border-t border-slate-100">
                    <button type="button" wire:click="$set('showReverseModal', false)" class="px-3.5 py-2 rounded-xl border border-slate-300 font-semibold text-slate-700 cursor-pointer">Cancel</button>
                    @if ($reversingVoucherId)
                        <button type="button" wire:click="confirmReversal(true)" class="px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 font-extrabold cursor-pointer">
                            Reverse &amp; Edit Correct Entry
                        </button>
                    @endif
                    <button type="button" wire:click="confirmReversal(false)" class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-extrabold cursor-pointer">
                        Post Reversal Only
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- Printable Voucher Modal -->
    @if ($showPrintModal && $printVoucherData)
        <div class="fixed inset-0 z-50 bg-slate-900/60 flex items-center justify-center p-4" role="dialog" aria-modal="true">
            <div class="bg-white rounded-3xl max-w-lg w-full p-6 space-y-4 shadow-2xl border border-slate-200 text-xs">
                <div class="flex items-start justify-between border-b border-slate-200 pb-3">
                    <div>
                        <div class="text-[10px] font-black uppercase text-slate-500">{{ \App\Domain\Shared\Models\SystemSetting::clubName() }} • {{ $printVoucherData['title'] }}</div>
                        <h3 class="text-base font-extrabold text-slate-900">{{ $printVoucherData['number'] }}</h3>
                        <p class="font-mono text-[11px] text-slate-500">{{ $printVoucherData['date'] }} • Ledger: {{ $printVoucherData['journal_number'] }}</p>
                    </div>
                    <button type="button" wire:click="$set('showPrintModal', false)" class="text-slate-400 hover:text-slate-700 text-xl font-bold">&times;</button>
                </div>
                <div class="space-y-1 text-slate-700">
                    <div><strong>Narration:</strong> {{ $printVoucherData['narration'] }}</div>
                    @if ($printVoucherData['party'])<div><strong>Party:</strong> {{ $printVoucherData['party'] }}</div>@endif
                    @if ($printVoucherData['mode'])<div><strong>Mode:</strong> {{ $printVoucherData['mode'] }} {{ $printVoucherData['reference'] ? '(' . $printVoucherData['reference'] . ')' : '' }}</div>@endif
                </div>
                <table class="w-full border border-slate-200 rounded-xl overflow-hidden text-[11px]">
                    <thead class="bg-slate-100 font-bold text-slate-700">
                        <tr>
                            <th class="px-3 py-2 text-left">Account</th>
                            <th class="px-3 py-2 text-right">Debit (₹)</th>
                            <th class="px-3 py-2 text-right">Credit (₹)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($printVoucherData['lines'] as $l)
                            <tr>
                                <td class="px-3 py-1.5">{{ $l['code'] }} — {{ $l['name'] }}</td>
                                <td class="px-3 py-1.5 text-right font-mono">{{ $l['debit'] }}</td>
                                <td class="px-3 py-1.5 text-right font-mono">{{ $l['credit'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="flex justify-between pt-2 text-[11px] text-slate-500">
                    <span>Prepared by: {{ $printVoucherData['posted_by'] }}</span>
                    <span>Authorised Signatory</span>
                </div>
                <div class="flex justify-end gap-2 pt-2 print:hidden">
                    <button type="button" onclick="window.print()" class="px-4 py-2 rounded-xl bg-slate-900 text-white font-bold cursor-pointer">🖨️ Print Voucher</button>
                    <button type="button" wire:click="$set('showPrintModal', false)" class="px-4 py-2 rounded-xl border border-slate-300 font-semibold text-slate-700 cursor-pointer">Close</button>
                </div>
            </div>
        </div>
    @endif
</x-filament-panels::page>
