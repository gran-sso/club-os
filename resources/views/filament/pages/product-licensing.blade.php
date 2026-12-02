<x-filament-panels::page>
    <div class="space-y-6">

        @php
            $status = $licenseInfo['status'] ?? 'unknown';
            $isValid = $licenseInfo['valid'] ?? false;
            $activeModules = $licenseInfo['modules'] ?? ['membership'];
            $daysRemaining = $licenseInfo['days_remaining'] ?? null;
            $hasCustomKey = !empty($licenseInfo['raw_key']);
            $hasSyncToken = !empty($licenseInfo['has_sync_token']);
            $lastSyncedAt = $licenseInfo['last_synced_at'] ?? null;
        @endphp

        <!-- Top Header & Licensing Overview Banner -->
        <div class="p-6 bg-white border border-slate-200/90 rounded-2xl shadow-xs">
            <div class="flex flex-col xl:flex-row xl:items-center xl:justify-between gap-6">

                <!-- Left: Branding, Licensee & Edition -->
                <div class="flex items-start gap-4">
                    <div class="w-12 h-12 rounded-2xl {{ $isValid ? 'bg-gradient-to-tr from-teal-600 to-emerald-500' : 'bg-gradient-to-tr from-amber-600 to-red-500' }} flex items-center justify-center font-black text-white text-xl shadow-xs shrink-0">
                        <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                        </svg>
                    </div>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2.5">
                            <h2 class="text-lg sm:text-xl font-extrabold text-slate-900 tracking-tight">
                                {{ $licenseInfo['edition'] ?? 'Club OS Enterprise' }}
                            </h2>
                            @if($status === 'active')
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider bg-emerald-50 text-emerald-800 border border-emerald-200">
                                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                                    Certified Active
                                </span>
                            @elseif($status === 'evaluation')
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider bg-amber-50 text-amber-800 border border-amber-200">
                                    <span class="w-2 h-2 rounded-full bg-amber-500"></span>
                                    Evaluation Mode
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-bold uppercase tracking-wider bg-red-50 text-red-800 border border-red-200">
                                    <span class="w-2 h-2 rounded-full bg-red-500"></span>
                                    {{ $licenseInfo['status_label'] ?? 'Unlicensed' }}
                                </span>
                            @endif
                        </div>

                        <div class="flex flex-wrap items-center gap-y-1 gap-x-4 mt-1.5 text-xs text-slate-600">
                            <span><strong>Licensee:</strong> {{ $licenseInfo['licensee'] ?? config('club.name') }}</span>
                            <span class="text-slate-300">•</span>
                            <span><strong>Club Code:</strong> {{ $licenseInfo['club_code'] ?? config('club.short_name') }}</span>
                            <span class="text-slate-300">•</span>
                            <span><strong>License Type:</strong> <span class="font-bold text-teal-800">{{ !empty($licenseInfo['is_perpetual']) ? 'Perpetual (Lifetime)' : 'Subscription' }}</span></span>
                            @if(!empty($licenseInfo['amc_valid_until']))
                                <span class="text-slate-300">•</span>
                                <span><strong>AMC Active Until:</strong> {{ \Carbon\Carbon::parse($licenseInfo['amc_valid_until'])->format('d M Y') }}</span>
                                @if(isset($licenseInfo['amc_days_remaining']))
                                    @if(!empty($licenseInfo['is_amc_expired']))
                                        <span class="font-bold text-amber-700">(AMC Renewal Due)</span>
                                    @else
                                        <span class="font-bold text-emerald-700">({{ $licenseInfo['amc_days_remaining'] }} days)</span>
                                    @endif
                                @endif
                            @elseif(!empty($licenseInfo['expires_at']))
                                <span class="text-slate-300">•</span>
                                <span><strong>Valid Until:</strong> {{ \Carbon\Carbon::parse($licenseInfo['expires_at'])->format('d M Y') }}</span>
                                @if($daysRemaining !== null)
                                    <span class="font-bold {{ $daysRemaining > 30 ? 'text-emerald-700' : 'text-red-700' }}">({{ $daysRemaining }} days remaining)</span>
                                @endif
                            @endif
                            @if($hasSyncToken)
                                <span class="text-slate-300">•</span>
                                <span class="text-emerald-700 font-semibold">Auto-Sync Active</span>
                                @if($lastSyncedAt)
                                    <span class="text-slate-400">({{ \Carbon\Carbon::parse($lastSyncedAt)->diffForHumans() }})</span>
                                @endif
                            @endif
                        </div>
                    </div>
                </div>

                <!-- Right: System ID & Action Buttons -->
                <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                    <!-- System ID Pill with Copy Button -->
                    <div x-data="{ copied: false }" class="inline-flex items-center justify-between gap-2 px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-mono text-slate-700">
                        <span class="text-[11px] font-sans font-medium text-slate-500">System ID:</span>
                        <span class="font-bold text-slate-900 tracking-wider">{{ $systemId }}</span>
                        <button type="button"
                            x-on:click="navigator.clipboard.writeText('{{ $systemId }}'); copied = true; setTimeout(() => copied = false, 2500)"
                            class="p-1 hover:bg-slate-200 text-slate-500 hover:text-slate-900 rounded-md transition-colors"
                            title="Copy System ID to clipboard">
                            <span x-show="!copied">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7v8a2 2 0 002 2h6M8 7V5a2 2 0 012-2h4.586a1 1 0 01.707.293l4.414 4.414a1 1 0 01.293.707V15a2 2 0 01-2 2h-2M8 7H6a2 2 0 00-2 2v10a2 2 0 002 2h8a2 2 0 002-2v-2"/></svg>
                            </span>
                            <span x-show="copied" class="text-[10px] font-sans font-bold text-teal-700" style="display: none;">Copied!</span>
                        </button>
                    </div>

                    <!-- 1-Step Online Activation Button -->
                    <button type="button"
                        wire:click="openActivateModal"
                        class="h-10 px-4 inline-flex items-center justify-center gap-2 bg-teal-800 hover:bg-teal-900 text-white font-bold text-xs rounded-xl shadow-xs transition-all active:scale-98 cursor-pointer">
                        <svg class="w-4 h-4 text-teal-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                        </svg>
                        <span>Activate with Code</span>
                    </button>

                    @if($hasSyncToken)
                        <!-- Sync License Now Button -->
                        <button type="button"
                            wire:click="syncNow"
                            wire:loading.attr="disabled"
                            class="h-10 px-3.5 inline-flex items-center justify-center gap-1.5 bg-emerald-50 hover:bg-emerald-100 text-emerald-800 font-bold text-xs rounded-xl border border-emerald-200 shadow-2xs transition-all active:scale-98 cursor-pointer disabled:opacity-60">
                            <svg class="w-3.5 h-3.5" wire:loading.class="animate-spin" wire:target="syncNow" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                            </svg>
                            <span>Sync License Now</span>
                        </button>
                    @endif

                    <!-- Offline / Manual License Key Button -->
                    <button type="button"
                        wire:click="openInstallModal"
                        class="h-10 px-3.5 inline-flex items-center justify-center gap-1.5 bg-white hover:bg-slate-50 text-slate-700 hover:text-slate-900 font-bold text-xs rounded-xl border border-slate-300 shadow-2xs transition-all active:scale-98 cursor-pointer">
                        <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/>
                        </svg>
                        <span>Enter License Key</span>
                    </button>

                    @if($hasCustomKey || $hasSyncToken)
                        <button type="button"
                            wire:click="resetToDefault"
                            wire:confirm="Revert to environment default license mode? Any custom installed license key and sync link will be cleared."
                            class="h-10 px-3 inline-flex items-center justify-center gap-1.5 bg-white hover:bg-slate-50 text-slate-600 hover:text-slate-900 font-bold text-xs rounded-xl border border-slate-300 shadow-2xs transition-all active:scale-98 cursor-pointer">
                            <span>Reset</span>
                        </button>
                    @endif
                </div>

            </div>
        </div>

        <!-- Section: Modular Product Catalog -->
        <div>
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h3 class="text-base font-bold text-slate-900">Commercial Module Catalog</h3>
                    <p class="text-xs text-slate-500">Each module operates autonomously on our single ledger architecture without breaking database integrity.</p>
                </div>
                <div class="text-xs font-semibold text-slate-600 bg-slate-100 border border-slate-200 px-3 py-1.5 rounded-xl">
                    {{ count($activeModules) }} Active / {{ count($modulesCatalog) }} Total Modules
                </div>
            </div>

            <!-- Modules Grid -->
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                @foreach($modulesCatalog as $modId => $mod)
                    @php
                        $isModActive = in_array($modId, $activeModules, true);
                        $isCore = !empty($mod['is_core']);

                        // Destination routes for quick access
                        $routeMap = [
                            'membership' => '/admin/members',
                            'member_portal' => '/member/dashboard',
                            'pos_counter' => '/pos',
                            'inventory' => '/admin/inventory-items',
                            'food_contractor' => '/admin/contractor-settlement-batches',
                            'lodging' => '/admin/room-rack',
                            'sports' => '/admin/court-schedule',
                            'hardware_access' => '/admin/integration-status',
                            'tally_bridge' => '/admin/integration-status',
                            'accounting' => '/admin/financial-reports',
                        ];
                        $targetUrl = $routeMap[$modId] ?? null;
                    @endphp

                    <div class="p-5 bg-white border {{ $isModActive ? 'border-emerald-200/90 shadow-xs' : 'border-slate-200/80 bg-slate-50/50' }} rounded-2xl flex flex-col justify-between transition-all">
                        
                        <div>
                            <!-- Header: Icon, Category & Status Pill -->
                            <div class="flex items-start justify-between gap-3 mb-3">
                                <div class="w-10 h-10 rounded-xl {{ $isModActive ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-slate-100 text-slate-400 border border-slate-200' }} flex items-center justify-center font-bold text-base shrink-0">
                                    @if($modId === 'membership')
                                        📇
                                    @elseif($modId === 'member_portal')
                                        📱
                                    @elseif($modId === 'pos_counter')
                                        ⚡️
                                    @elseif($modId === 'inventory')
                                        📦
                                    @elseif($modId === 'food_contractor')
                                        🍲
                                    @elseif($modId === 'lodging')
                                        🛎️
                                    @elseif($modId === 'sports')
                                        🏸
                                    @elseif($modId === 'hardware_access')
                                        🚪
                                    @elseif($modId === 'tally_bridge')
                                        🔄
                                    @elseif($modId === 'accounting')
                                        📊
                                    @else
                                        🧩
                                    @endif
                                </div>

                                <div class="flex flex-col items-end gap-1">
                                    @if($isModActive)
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-200">
                                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                            Active
                                        </span>
                                    @else
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-600 border border-slate-200">
                                            <svg class="w-3 h-3 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                                            Locked
                                        </span>
                                    @endif
                                    <span class="text-[10px] font-medium text-slate-400">{{ $mod['tier'] }}</span>
                                </div>
                            </div>

                            <!-- Title & Description -->
                            <h4 class="text-sm font-extrabold text-slate-900 tracking-tight mb-1">
                                {{ $mod['name'] }}
                            </h4>
                            <p class="text-xs text-slate-500 leading-relaxed mb-4">
                                {{ $mod['description'] }}
                            </p>
                        </div>

                        <!-- Footer Link / Status -->
                        <div class="pt-3 border-t border-slate-100 flex items-center justify-between text-xs">
                            <span class="text-[11px] font-semibold text-slate-400">{{ $mod['category'] }}</span>

                            @if($isModActive && $targetUrl)
                                <a href="{{ $targetUrl }}" class="inline-flex items-center gap-1 text-xs font-bold text-teal-800 hover:text-teal-950 hover:underline">
                                    <span>Launch</span>
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                                </a>
                            @elseif($isCore)
                                <span class="text-[11px] font-bold text-emerald-800">Foundation</span>
                            @else
                                <span class="text-[11px] font-medium text-slate-400">Add-on Module</span>
                            @endif
                        </div>

                    </div>
                @endforeach
            </div>
        </div>

        <!-- Information & Acquisition Card -->
        <div class="p-5 bg-gradient-to-r from-slate-900 to-teal-950 rounded-2xl text-white shadow-xs">
            <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
                <div>
                    <h4 class="text-sm font-bold text-white flex items-center gap-2">
                        <span>Need to activate additional modules or renew your AMC?</span>
                    </h4>
                    <p class="text-xs text-slate-300 mt-1 max-w-2xl leading-relaxed">
                        To add new modules to your perpetual license or renew your Annual Maintenance Contract (AMC), please contact software support quoting your <strong>System ID ({{ $systemId }})</strong>.
                    </p>
                </div>
                <div class="shrink-0">
                    <a href="https://www.skysysonline.com/" target="_blank" rel="noopener noreferrer"
                        class="h-9 px-4 inline-flex items-center justify-center gap-2 bg-teal-500 hover:bg-teal-400 text-slate-950 font-bold text-xs rounded-xl shadow-xs transition-all cursor-pointer">
                        <span>Contact Support</span>
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                    </a>
                </div>
            </div>
        </div>

        <!-- 1-Step Activation Code Modal Dialog -->
        @if($showActivateModal)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-950/60 backdrop-blur-xs flex items-center justify-center p-4"
                @keydown.escape.window="$wire.closeActivateModal()">
                <div class="relative w-full max-w-md bg-white rounded-2xl shadow-2xl border border-slate-200 overflow-hidden" wire:click.outside="closeActivateModal">

                    <!-- Modal Header -->
                    <div class="px-6 py-4 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <div class="w-8 h-8 rounded-lg bg-teal-100 text-teal-800 flex items-center justify-center font-bold text-sm">
                                ⚡
                            </div>
                            <div>
                                <h3 class="text-sm font-extrabold text-slate-900">Online License Activation</h3>
                                <p class="text-[11px] text-slate-500">Bind this server and pull your license automatically.</p>
                            </div>
                        </div>
                        <button type="button" wire:click="closeActivateModal" class="text-slate-400 hover:text-slate-600 p-1">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>

                    <!-- Modal Body -->
                    <div class="p-6 space-y-4">
                        @if($activationError)
                            <div class="p-3 bg-red-50 border border-red-200 rounded-xl text-xs text-red-800 flex items-start gap-2">
                                <svg class="w-4 h-4 text-red-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <span>{{ $activationError }}</span>
                            </div>
                        @endif

                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">
                                Activation Code
                            </label>
                            <input
                                type="text"
                                wire:model="activationCodeInput"
                                placeholder="MC-PROD-8F3K-29XA"
                                class="w-full text-sm font-mono uppercase tracking-wider p-3 bg-slate-50 border border-slate-300 rounded-xl focus:ring-2 focus:ring-teal-500 focus:border-teal-500 focus:bg-white transition-all" />
                            <p class="text-[11px] text-slate-400 mt-1">
                                System ID <code class="bg-slate-100 px-1 py-0.5 rounded">{{ $systemId }}</code> will be registered automatically.
                            </p>
                        </div>

                        <div class="p-3 bg-teal-50/70 border border-teal-200/80 rounded-xl text-[11px] text-teal-900 leading-relaxed">
                            <strong>Seamless Updates:</strong> Once activated, future module upgrades and AMC renewals sync automatically in the background while continuing to work offline.
                        </div>
                    </div>

                    <!-- Modal Footer -->
                    <div class="px-6 py-3.5 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-2.5">
                        <button type="button" wire:click="closeActivateModal"
                            class="px-4 py-2 text-xs font-bold text-slate-600 hover:text-slate-800 bg-white border border-slate-300 rounded-xl hover:bg-slate-50 transition-all cursor-pointer">
                            Cancel
                        </button>
                        <button type="button" wire:click="activateWithCode"
                            wire:loading.attr="disabled"
                            class="px-5 py-2 text-xs font-bold text-white bg-teal-800 hover:bg-teal-900 rounded-xl shadow-xs transition-all active:scale-98 cursor-pointer flex items-center gap-1.5 disabled:opacity-60">
                            <svg class="w-3.5 h-3.5 text-teal-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                            <span wire:loading.remove wire:target="activateWithCode">Activate Online</span>
                            <span wire:loading wire:target="activateWithCode">Activating...</span>
                        </button>
                    </div>

                </div>
            </div>
        @endif

        <!-- Enter License Key Modal Dialog -->
        @if($showInstallModal)
            <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-950/60 backdrop-blur-xs flex items-center justify-center p-4"
                @keydown.escape.window="$wire.closeInstallModal()">
                <div class="relative w-full max-w-xl bg-white rounded-2xl shadow-2xl border border-slate-200 overflow-hidden" wire:click.outside="closeInstallModal">
                    
                    <!-- Modal Header -->
                    <div class="px-6 py-4 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
                        <div class="flex items-center gap-2.5">
                            <div class="w-8 h-8 rounded-lg bg-teal-100 text-teal-800 flex items-center justify-center font-bold text-sm">
                                🔑
                            </div>
                            <div>
                                <h3 class="text-sm font-extrabold text-slate-900">Install Product License Key</h3>
                                <p class="text-[11px] text-slate-500">Paste your official Skysys offline-verifiable license key string.</p>
                            </div>
                        </div>
                        <button type="button" wire:click="closeInstallModal" class="text-slate-400 hover:text-slate-600 p-1">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>

                    <!-- Modal Body -->
                    <div class="p-6 space-y-4">
                        @if($validationError)
                            <div class="p-3 bg-red-50 border border-red-200 rounded-xl text-xs text-red-800 flex items-start gap-2">
                                <svg class="w-4 h-4 text-red-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <span>{{ $validationError }}</span>
                            </div>
                        @endif

                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1">
                                Skysys License Key String
                            </label>
                            <textarea
                                wire:model="licenseKeyInput"
                                rows="5"
                                placeholder="SKYSYS-LIC-eyJjbHViX25hbWUiOiJNYWxhYmFyIENsdWIiLCJlZGl0aW9uIjoiRW50ZXJwcmlzZSIsIm1vZHVsZXMiOlsibWVtYmVyc2hpcCIsInBvc19jb3VudGVyIl0sImV4cGlyZXNfYXQiOiIyMDI3LTEyLTMxIn0=.9a3f..."
                                class="w-full text-xs font-mono p-3 bg-slate-50 border border-slate-300 rounded-xl focus:ring-2 focus:ring-teal-500 focus:border-teal-500 focus:bg-white transition-all"></textarea>
                            <p class="text-[11px] text-slate-400 mt-1">
                                Format: <code class="bg-slate-100 px-1 py-0.5 rounded">SKYSYS-LIC-{BASE64_PAYLOAD}.{HEX_SIGNATURE}</code>
                            </p>
                        </div>

                        <div class="p-3 bg-teal-50/70 border border-teal-200/80 rounded-xl text-[11px] text-teal-900 leading-relaxed">
                            <strong>Note:</strong> Modifying the license updates your accessible back-office resources and point-of-sale terminals instantly. System data and member balances remain completely preserved regardless of module status.
                        </div>
                    </div>

                    <!-- Modal Footer -->
                    <div class="px-6 py-3.5 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-2.5">
                        <button type="button" wire:click="closeInstallModal"
                            class="px-4 py-2 text-xs font-bold text-slate-600 hover:text-slate-800 bg-white border border-slate-300 rounded-xl hover:bg-slate-50 transition-all cursor-pointer">
                            Cancel
                        </button>
                        <button type="button" wire:click="installKey"
                            class="px-5 py-2 text-xs font-bold text-white bg-teal-800 hover:bg-teal-900 rounded-xl shadow-xs transition-all active:scale-98 cursor-pointer flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5 text-teal-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                            <span>Verify &amp; Activate</span>
                        </button>
                    </div>

                </div>
            </div>
        @endif

    </div>
</x-filament-panels::page>
