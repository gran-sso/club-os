<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-100 text-slate-800">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? 'Counter POS' }} — {{ \App\Domain\Shared\Models\SystemSetting::clubName() }}</title>

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

    <!-- PWA Manifest & Meta Tags -->
    <link rel="manifest" href="/manifest.json">
    <meta name="theme-color" content="#d97706">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="{{ \App\Domain\Shared\Models\SystemSetting::clubName() }}">
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="icon" type="image/png" sizes="32x32" href="/icons/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/icons/favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/icons/apple-touch-icon.png">
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles

    <style>
        body {
            font-family: 'Outfit', sans-serif;
        }
        .font-mono {
            font-family: 'JetBrains Mono', monospace;
        }
    </style>
</head>
<body class="h-full flex flex-col bg-slate-100 text-slate-800 antialiased selection:bg-amber-500 selection:text-white">
    <!-- Top Bar -->
    @php
        $activeCounterBanner = null;
        $isBarCounterBanner = false;
        if (request()->routeIs('waiter.orders')) {
            $activeCounterBanner = 'MOBILE WAITER ORDERS';
            $isBarCounterBanner = true;
        } elseif (request()->routeIs('kitchen.kot')) {
            $activeCounterBanner = 'KITCHEN KOT DISPLAY';
            $isBarCounterBanner = false;
        } elseif (request()->routeIs('pos') && auth('web')->check()) {
            $openShiftBanner = \App\Domain\Billing\Models\Shift::where('user_id', auth('web')->id())
                ->where('status', \App\Domain\Shared\Enums\ShiftStatus::OPEN)
                ->with('counter')
                ->first();
            if ($openShiftBanner?->counter) {
                $activeCounterBanner = strtoupper($openShiftBanner->counter->name);
                $isBarCounterBanner = $openShiftBanner->counter->isBarTableGrid();
            }
        }
    @endphp
    <header x-data="{ counterName: @js($activeCounterBanner), isBar: @js($isBarCounterBanner) }"
        @counter-banner-updated.window="counterName = $event.detail.counterName; isBar = !!$event.detail.isBar"
        class="border-b border-slate-200/90 bg-white/95 backdrop-blur-md sticky top-0 z-40 shadow-xs print:hidden no-print">
        <div class="max-w-[1520px] mx-auto px-3 sm:px-5 lg:px-6 min-h-14 py-1.5 grid grid-cols-[1fr_auto] md:grid-cols-[1fr_auto_1fr] items-center gap-3">
            <!-- Left: Clean Club Brand -->
            <div class="flex items-center min-w-0">
                <a href="{{ url('/') }}" class="flex items-center space-x-2.5 group min-w-0">
                    <div class="w-9 h-9 rounded-xl bg-gradient-to-tr from-amber-600 via-amber-500 to-yellow-400 flex items-center justify-center font-bold text-slate-950 shadow-sm shadow-amber-500/20 group-hover:scale-105 transition-transform shrink-0">
                        {{ \App\Domain\Shared\Models\SystemSetting::clubShortName() }}
                    </div>
                    <div class="font-extrabold text-base sm:text-lg tracking-tight text-slate-900 truncate">
                        {{ \App\Domain\Shared\Models\SystemSetting::clubName() }}
                    </div>
                </a>
            </div>

            <!-- Center: Prominent Section / Counter Title -->
            <div class="hidden md:flex justify-center">
                <div id="top-bar-counter-title"
                    class="inline-flex items-center gap-2 px-4 py-1.5 rounded-xl bg-amber-500 text-slate-950 border border-amber-600/50 shadow-xs">
                    <span class="text-base" aria-hidden="true" x-text="counterName ? (isBar ? '🍸' : '🖥️') : '⚡'">{{ $activeCounterBanner ? ($isBarCounterBanner ? '🍸' : '🖥️') : '⚡' }}</span>
                    <span class="text-sm xl:text-base font-black uppercase tracking-wider whitespace-nowrap" x-text="counterName || 'COUNTER POS'">{{ $activeCounterBanner ?: 'COUNTER POS' }}</span>
                </div>
            </div>

            <!-- Right: Permitted Admin Shortcuts & Clean User Menu -->
            <nav class="flex items-center justify-end space-x-2">
                @php
                    $posUser = auth('web')->user();
                @endphp
                @if ($posUser && \App\Domain\Shared\Services\LicenseManager::isActive('pos_counter'))
                    @if ($posUser->hasClubPermission('pos.take_orders') && ! request()->routeIs('waiter.orders'))
                        <a href="{{ route('waiter.orders') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 transition-all hidden md:inline-flex items-center gap-1.5">
                            📱 Waiter Orders
                        </a>
                    @endif
                    @if ($posUser->hasClubPermission('kitchen.kot_view') && ! request()->routeIs('kitchen.kot'))
                        <a href="{{ route('kitchen.kot') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 transition-all hidden md:inline-flex items-center gap-1.5">
                            🍳 Kitchen KOT
                        </a>
                    @endif
                    @if ($posUser->hasClubPermission('counter.operate') && (request()->routeIs('waiter.orders') || request()->routeIs('kitchen.kot')))
                        <a href="{{ route('pos') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 transition-all inline-flex items-center gap-1.5">
                            🖥️ Counter POS
                        </a>
                    @endif
                @endif
                @if ($posUser && $posUser->canAccessPanel(\Filament\Facades\Filament::getPanel('admin')))
                    @if (\App\Domain\Shared\Services\LicenseManager::isActive('lodging') && $posUser->hasClubPermission('rooms.view_rack'))
                        <a href="{{ url('/admin/room-rack') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 transition-all hidden lg:inline-flex items-center gap-1.5">
                            🏨 {{ \App\Domain\Tariff\Models\Facility::roomRackLabel() }}
                        </a>
                    @endif
                    @if (\App\Domain\Shared\Services\LicenseManager::isActive('sports') && $posUser->hasClubPermission('courts.view_schedule'))
                        <a href="{{ url('/admin/court-schedule') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 transition-all hidden xl:inline-flex items-center gap-1.5">
                            🏸 Court Schedule
                        </a>
                    @endif
                    @if ($posUser->hasAnyClubPermission([
                        'users.manage', 'reports.view', 'members.view', 'members.manage',
                        'bills.view', 'bills.manage', 'shifts.view', 'shifts.manage',
                        'tariffs.view', 'tariffs.manage', 'promotions.view', 'promotions.manage',
                        'stock.view', 'stock.manage', 'purchases.view', 'purchases.manage',
                        'suppliers.view', 'suppliers.manage', 'contractors.view', 'contractors.manage',
                        'contractor.view', 'contractor.settle', 'expenses.view', 'expenses.manage',
                        'bank_accounts.view', 'bank_accounts.manage', 'accounts.view', 'accounts.manage',
                        'journals.view', 'journals.manage', 'periods.view', 'periods.manage',
                        'facilities.view', 'facilities.manage', 'integrations.view', 'integrations.manage',
                        'settings.manage', 'notices.manage', 'subscriptions.view', 'subscriptions.manage',
                        'categories.view', 'categories.manage',
                    ]))
                        <a href="{{ url('/admin') }}" class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 hover:text-slate-900 hover:bg-slate-100 transition-all inline-flex items-center gap-1.5">
                            🏛️ Club Admin
                        </a>
                    @endif
                @endif

                @auth('web')
                    @php
                        $staffUser = auth('web')->user();
                        $staffRoleLabel = $staffUser->roles?->first()?->name ?? 'Staff';
                        $staffInitials = strtoupper(substr((string) $staffUser->name, 0, 1));
                    @endphp
                    <div class="relative" x-data="{ userMenuOpen: false }">
                        <button type="button" @click="userMenuOpen = !userMenuOpen"
                            :aria-expanded="userMenuOpen ? 'true' : 'false'"
                            aria-haspopup="menu"
                            aria-label="User menu"
                            class="inline-flex items-center gap-2 pl-2 pr-2.5 py-1 rounded-xl bg-slate-100 hover:bg-slate-200/80 border border-slate-200 transition-colors cursor-pointer">
                            <span class="w-7 h-7 rounded-lg bg-slate-900 text-amber-400 font-bold text-xs flex items-center justify-center shrink-0">
                                {{ $staffInitials }}
                            </span>
                            <div class="text-left hidden sm:block leading-tight">
                                <div class="text-xs font-bold text-slate-900 max-w-[130px] truncate">{{ $staffUser->name }}</div>
                                <div class="text-[10px] text-amber-700 font-semibold capitalize">{{ $staffRoleLabel }}</div>
                            </div>
                            <svg class="w-3.5 h-3.5 text-slate-500 transition-transform duration-150" :class="{ 'rotate-180': userMenuOpen }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>

                        <div x-show="userMenuOpen" x-cloak
                            @click.outside="userMenuOpen = false"
                            @keydown.escape.window="userMenuOpen = false"
                            x-transition:enter="transition ease-out duration-150"
                            x-transition:enter-start="opacity-0 scale-95 -translate-y-1"
                            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                            x-transition:leave="transition ease-in duration-100"
                            x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                            x-transition:leave-end="opacity-0 scale-95 -translate-y-1"
                            role="menu"
                            class="absolute right-0 mt-2 w-56 rounded-2xl bg-white border border-slate-200 shadow-xl py-1.5 z-50">
                            <div class="px-3.5 py-2 border-b border-slate-100">
                                <div class="text-xs font-bold text-slate-900 truncate">{{ $staffUser->name }}</div>
                                <div class="text-[11px] text-slate-500 font-mono truncate">{{ $staffUser->username }} &bull; {{ ucfirst($staffRoleLabel) }}</div>
                            </div>

                            <a href="{{ route('password.change') }}" role="menuitem"
                                class="flex items-center gap-2.5 px-3.5 py-2 text-xs font-semibold text-slate-700 hover:bg-amber-50 hover:text-amber-950 transition-colors">
                                <svg class="w-4 h-4 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" />
                                </svg>
                                <span>Change Password</span>
                            </a>

                            <form method="POST" action="{{ route('logout') }}" class="border-t border-slate-100 mt-1 pt-1">
                                @csrf
                                <button type="submit" role="menuitem"
                                    class="w-full flex items-center gap-2.5 px-3.5 py-2 text-xs font-semibold text-rose-600 hover:bg-rose-50 transition-colors cursor-pointer text-left">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                                    </svg>
                                    <span>Sign Out</span>
                                </button>
                            </form>
                        </div>
                    </div>
                @endauth
            </nav>
        </div>
    </header>

    <!-- Main Content -->
    <main class="flex-1 flex flex-col">
        {{ $slot }}
    </main>

    @livewireScripts

    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/sw.js').catch((err) => {
                    console.warn('PWA service worker registration skipped:', err);
                });
            });
        }
    </script>
</body>
</html>
