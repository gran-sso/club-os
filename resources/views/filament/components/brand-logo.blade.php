@php
    $roleName = auth()->user()?->roles?->first()?->name;
    $badgeText = match (strtolower($roleName ?? '')) {
        'admin', 'administrator' => 'Admin',
        'manager' => 'Manager',
        'cashier' => 'Cashier',
        'reception' => 'Reception',
        'accountant' => 'Accounts',
        'auditor' => 'Auditor',
        default => auth()->check() ? 'Staff' : 'Club OS',
    };
@endphp

<div class="flex items-center gap-3 py-1">
    <div class="w-9 h-9 rounded-xl bg-gradient-to-tr from-amber-600 via-amber-500 to-yellow-400 flex items-center justify-center font-extrabold text-slate-950 text-base shadow-sm shadow-amber-500/30">
        {{ \App\Domain\Shared\Models\SystemSetting::clubShortName() }}
    </div>
    <div class="leading-tight">
        <div class="font-extrabold text-base tracking-tight text-slate-900 flex items-center gap-1.5">
            <span>{{ \App\Domain\Shared\Models\SystemSetting::clubName() }}</span>
            <span class="text-[10px] font-semibold font-mono px-1.5 py-0.2 rounded-full bg-amber-50 text-amber-800 border border-amber-200">{{ $badgeText }}</span>
        </div>
    </div>
</div>
