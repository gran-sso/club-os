<x-filament-panels::page>
    <div class="space-y-6">
        <div class="p-5 bg-white border border-slate-200 rounded-2xl shadow-xs space-y-5">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-slate-100 pb-3.5">
                <div>
                    <h2 class="text-base font-extrabold text-slate-900">Attended Card Tap &amp; Facility Entry Desk</h2>
                    <p class="text-xs text-slate-500">
                        Tap a member RFID card on the USB reader anywhere on this page (or select a member / pass code below).
                    </p>
                </div>
                <span class="px-3 py-1 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
                    USB Card Wedge Active
                </span>
            </div>

            @if ($errorBanner)
                <div class="p-3.5 rounded-xl bg-rose-50 border border-rose-300 text-xs font-bold text-rose-900">
                    🚫 {{ $errorBanner }}
                </div>
            @endif

            @if ($lastActionResult)
                <div class="p-4 rounded-xl bg-emerald-50 border border-emerald-300 text-xs text-emerald-950 flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="font-extrabold">✅ Access Granted: {{ $lastActionResult['holder_name'] ?? 'Member' }}</span>
                        <span class="block text-[11px] text-emerald-800 mt-0.5">{{ $lastActionResult['reason'] }}</span>
                    </div>
                    @if (isset($lastActionResult['remaining_wallet_paise']) && $lastActionResult['remaining_wallet_paise'] !== null)
                        <span class="px-3 py-1 rounded-lg bg-white border border-emerald-300 font-mono font-bold text-emerald-900">
                            Wallet Remaining: ₹{{ number_format($lastActionResult['remaining_wallet_paise'] / 100, 2) }}
                        </span>
                    @endif
                </div>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Facility / Pool / Court</label>
                    <select wire:model.live="selectedFacilityId" class="w-full px-3 py-2.5 rounded-xl border border-slate-300 bg-slate-50 text-xs font-bold text-slate-900">
                        @foreach ($facilities as $fac)
                            <option value="{{ $fac->id }}">{{ $fac->name }} ({{ $fac->billingModeLabel() }})</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Tap RFID Card, Scan QR, or Enter Pass Code</label>
                    <div class="flex gap-2">
                        <input type="text" wire:model="scanInput" wire:keydown.enter="lookupToken"
                            placeholder="Scan card, QR, or PASS-..."
                            class="w-full px-3 py-2.5 rounded-xl border border-slate-300 bg-slate-50 text-xs font-mono font-semibold text-slate-900" />
                        <button type="button" wire:click="lookupToken"
                            class="px-3.5 py-2 rounded-xl bg-slate-900 text-white text-xs font-bold cursor-pointer shrink-0">
                            Lookup
                        </button>
                        <x-webcam-qr-scanner wireMethod="scanCardToken" label="Webcam QR" />
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">Or Select Active Member</label>
                    <select wire:model.live="selectedMemberId" class="w-full px-3 py-2.5 rounded-xl border border-slate-300 bg-slate-50 text-xs font-semibold text-slate-900">
                        <option value="">-- Choose Member --</option>
                        @foreach (\App\Domain\Membership\Models\Member::with('person')->where('status', 'active')->orderBy('membership_number')->get() as $m)
                            <option value="{{ $m->id }}">{{ $m->membership_number }} — {{ $m->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            @if ($previewResult)
                <div class="p-4 rounded-2xl border {{ ($previewResult['allowed'] ?? false) ? 'bg-slate-50 border-slate-300' : 'bg-rose-50 border-rose-300' }} space-y-3 text-xs">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <span class="font-extrabold text-sm text-slate-900">{{ $previewResult['holder_name'] ?? 'Customer' }}</span>
                            @if (!empty($previewResult['membership_number']))
                                <span class="ml-2 px-2 py-0.5 rounded bg-amber-100 text-amber-900 font-mono text-[11px] font-bold">{{ $previewResult['membership_number'] }}</span>
                            @endif
                            <span class="block text-[11px] text-slate-600 mt-0.5">{{ $previewResult['reason'] }}</span>
                        </div>

                        <div class="text-right">
                            <span class="text-[10px] uppercase font-bold text-slate-500 block">Charge</span>
                            <span class="text-lg font-mono font-black text-slate-900">
                                ₹{{ number_format(($previewResult['charge_paise'] ?? 0) / 100, 2) }}
                            </span>
                            @if (isset($previewResult['wallet_balance_paise']))
                                <span class="block text-[11px] font-mono text-slate-600">
                                    Wallet: ₹{{ number_format($previewResult['wallet_balance_paise'] / 100, 2) }}
                                </span>
                            @endif
                        </div>
                    </div>

                    @if (($previewResult['charge_paise'] ?? 0) > 0)
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-slate-200">
                            <div>
                                <label class="block text-[10px] font-bold uppercase text-slate-600 mb-1">Attended Settlement Tender</label>
                                <select wire:model.live="tenderMode" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white text-xs font-bold text-slate-900">
                                    <option value="prepaid">Prepaid Member Wallet / Card</option>
                                    <option value="cash">Cash (Attended Shift)</option>
                                    <option value="digital">Digital UPI / Card (Attended Shift)</option>
                                </select>
                            </div>
                            @if ($tenderMode !== 'prepaid')
                                <div>
                                    <label class="block text-[10px] font-bold uppercase text-slate-600 mb-1">Active Counter Shift</label>
                                    <select wire:model="shiftId" class="w-full px-3 py-2 rounded-xl border border-slate-300 bg-white text-xs font-bold text-slate-900">
                                        @foreach ($openShifts as $s)
                                            <option value="{{ $s->id }}">{{ $s->shift_number }} ({{ $s->counter?->name }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="flex justify-end pt-2">
                        <button type="button" wire:click="admitEntry"
                            @if (!($previewResult['allowed'] ?? false)) disabled @endif
                            class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white font-bold text-xs cursor-pointer">
                            ✓ Authorize &amp; Log Check-In
                        </button>
                    </div>
                </div>
            @endif
        </div>

        @if ($pendingExceptions->isNotEmpty())
            <div class="p-5 bg-white border border-amber-300 rounded-2xl shadow-xs space-y-3">
                <h3 class="text-sm font-extrabold text-amber-950">Gate Failures &amp; Unknown Outcomes Requiring Action</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-amber-50 text-[10px] uppercase font-bold text-amber-900">
                            <tr>
                                <th class="px-3 py-2">Auth Code</th>
                                <th class="px-3 py-2">Facility</th>
                                <th class="px-3 py-2">Member</th>
                                <th class="px-3 py-2">Outcome</th>
                                <th class="px-3 py-2">Charge</th>
                                <th class="px-3 py-2 text-right">Resolution</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($pendingExceptions as $auth)
                                <tr>
                                    <td class="px-3 py-2 font-mono font-bold">{{ $auth->authorization_code }}</td>
                                    <td class="px-3 py-2">{{ $auth->facility?->name ?? $auth->facility_code }}</td>
                                    <td class="px-3 py-2">{{ $auth->member?->name ?? 'Guest' }}</td>
                                    <td class="px-3 py-2">
                                        @php
                                            $isTimedOutIssued = $auth->outcome === 'issued' && $auth->expires_at?->isPast();
                                            $outcomeBadgeClass = match (true) {
                                                $auth->outcome === 'gate_failed' => 'bg-rose-100 text-rose-800',
                                                $auth->outcome === 'expired' => 'bg-orange-100 text-orange-900',
                                                $isTimedOutIssued => 'bg-purple-100 text-purple-900',
                                                default => 'bg-amber-100 text-amber-900',
                                            };
                                            $outcomeLabel = $isTimedOutIssued ? 'missing outcome (timed out)' : str_replace('_', ' ', $auth->outcome);
                                        @endphp
                                        <span class="px-2 py-0.5 rounded font-bold uppercase text-[10px] {{ $outcomeBadgeClass }}">
                                            {{ $outcomeLabel }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 font-mono">₹{{ number_format(($auth->facilityUsage?->charge_paise ?? 0) / 100, 2) }}</td>
                                    <td class="px-3 py-2 text-right space-x-1.5">
                                        @if ($auth->outcome === 'gate_failed')
                                            <button type="button" wire:click="retryFailedAuth({{ $auth->id }})" class="px-2.5 py-1 rounded bg-emerald-600 text-white text-[11px] font-bold cursor-pointer">Retry Gate</button>
                                            <button type="button" wire:click="reverseFailedAuth({{ $auth->id }})" class="px-2.5 py-1 rounded bg-rose-600 text-white text-[11px] font-bold cursor-pointer">Reverse / Refund</button>
                                        @elseif ($auth->outcome === 'expired')
                                            <button type="button" wire:click="resolveUnknownAuth({{ $auth->id }}, 'confirm_entered')" class="px-2.5 py-1 rounded bg-slate-800 text-white text-[11px] font-bold cursor-pointer">Confirm Entered</button>
                                            <button type="button" wire:click="retryFailedAuth({{ $auth->id }})" class="px-2.5 py-1 rounded bg-emerald-600 text-white text-[11px] font-bold cursor-pointer">Retry Gate</button>
                                            <button type="button" wire:click="reverseFailedAuth({{ $auth->id }})" class="px-2.5 py-1 rounded bg-rose-600 text-white text-[11px] font-bold cursor-pointer">Reverse / Refund</button>
                                        @else
                                            <button type="button" wire:click="resolveUnknownAuth({{ $auth->id }}, 'confirm_entered')" class="px-2.5 py-1 rounded bg-slate-800 text-white text-[11px] font-bold cursor-pointer">Confirm Entered</button>
                                            <button type="button" wire:click="resolveUnknownAuth({{ $auth->id }}, 'confirm_failed_reverse')" class="px-2.5 py-1 rounded bg-rose-600 text-white text-[11px] font-bold cursor-pointer">Confirm Failed &amp; Refund</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="p-5 bg-white border border-slate-200 rounded-2xl shadow-xs space-y-3">
            <h3 class="text-sm font-extrabold text-slate-900">Recent Facility Check-Ins &amp; Charges</h3>
            @if ($recentUsages->isEmpty())
                <p class="text-xs text-slate-500">No facility check-ins recorded yet.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 text-[10px] uppercase font-bold text-slate-600">
                            <tr>
                                <th class="px-3 py-2">Usage #</th>
                                <th class="px-3 py-2">Time</th>
                                <th class="px-3 py-2">Facility</th>
                                <th class="px-3 py-2">Member / Guest</th>
                                <th class="px-3 py-2">Settlement</th>
                                <th class="px-3 py-2 text-right">Amount</th>
                                <th class="px-3 py-2">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($recentUsages as $u)
                                <tr>
                                    <td class="px-3 py-2 font-mono font-bold">{{ $u->usage_number }}</td>
                                    <td class="px-3 py-2 text-slate-500">{{ $u->used_at?->format('d M H:i:s') }}</td>
                                    <td class="px-3 py-2">{{ $u->facility?->name ?? $u->facility_code }}</td>
                                    <td class="px-3 py-2">{{ $u->member?->name ?? $u->guest?->name ?? '—' }}</td>
                                    <td class="px-3 py-2 font-mono text-[11px]">{{ $u->settlement_source }}</td>
                                    <td class="px-3 py-2 text-right font-mono font-bold">₹{{ number_format($u->charge_paise / 100, 2) }}</td>
                                    <td class="px-3 py-2 uppercase text-[10px] font-bold">{{ $u->status }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <x-card-scanner-listener wireMethod="scanCardToken" minLength="6" maxIntervalMs="45" cooldownMs="1500" />
</x-filament-panels::page>
