<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gate Pass Verification — {{ $clubName }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-4">
    <div class="w-full max-w-sm rounded-3xl bg-slate-900 border {{ $result['valid'] ? 'border-emerald-500/50' : 'border-rose-500/50' }} shadow-2xl overflow-hidden">
        <div class="px-5 py-4 bg-slate-950/70 border-b border-slate-800 flex items-center justify-between">
            <div class="flex items-center gap-2.5">
                <span class="w-8 h-8 rounded-xl bg-amber-500 text-slate-950 font-black text-xs flex items-center justify-center">
                    {{ strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $clubName) ?: 'MC', 0, 2)) }}
                </span>
                <div>
                    <div class="text-xs font-extrabold uppercase tracking-wider text-white">{{ $clubName }}</div>
                    <div class="text-[10px] text-slate-400">Digital Gate Pass Verification</div>
                </div>
            </div>
            <span class="px-2.5 py-1 rounded-full text-[10px] font-extrabold uppercase tracking-wider {{ $result['valid'] ? 'bg-emerald-500/15 text-emerald-300 border border-emerald-500/30' : 'bg-rose-500/15 text-rose-300 border border-rose-500/30' }}">
                {{ $result['valid'] ? 'Verified' : strtoupper($result['status']) }}
            </span>
        </div>

        <div class="p-6 space-y-5 text-center">
            @if ($result['valid'] && $member)
                <div class="w-16 h-16 mx-auto rounded-2xl bg-emerald-500/15 border border-emerald-500/40 flex items-center justify-center text-emerald-400 text-3xl font-black">
                    &#10003;
                </div>
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-widest text-emerald-400">Active Club Standing</div>
                    <h1 class="text-xl font-black text-white mt-1">{{ $member->name }}</h1>
                    <p class="text-xs font-mono text-amber-400 font-bold mt-0.5">{{ $member->membership_number }}</p>
                </div>

                <div class="p-3.5 rounded-2xl bg-slate-950/70 border border-slate-800 text-left space-y-2 text-xs">
                    <div class="flex justify-between">
                        <span class="text-slate-400">Category</span>
                        <span class="font-bold text-white">{{ $member->category?->name ?? 'Member' }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-400">RFID Card</span>
                        <span class="font-mono font-bold text-slate-200">{{ $card?->card_number ?? 'Digital Token' }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-400">Pass Valid Until</span>
                        <span class="font-mono font-bold text-emerald-300">{{ $expiresAt?->format('h:i:s A') ?? 'Active' }}</span>
                    </div>
                </div>
            @else
                <div class="w-16 h-16 mx-auto rounded-2xl bg-rose-500/15 border border-rose-500/40 flex items-center justify-center text-rose-400 text-3xl font-black">
                    !
                </div>
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-widest text-rose-400">
                        {{ $result['status'] === 'expired' ? 'Gate Token Expired' : 'Verification Denied' }}
                    </div>
                    <h1 class="text-lg font-extrabold text-white mt-1">
                        {{ $member?->name ?? 'Invalid Digital Gate Pass' }}
                    </h1>
                    <p class="text-xs text-slate-300 mt-1.5">{{ $result['reason'] }}</p>
                </div>
            @endif

            <p class="text-[10px] text-slate-500">
                Cryptographically verified by Club OS server &bull; Checked at {{ now()->format('d M Y, h:i A') }}
            </p>
        </div>
    </div>
</body>
</html>
