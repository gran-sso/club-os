<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-50 text-slate-800">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Module Not Licensed — {{ config('club.name', 'Malabar Club') }}</title>

    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800;900&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        body { font-family: 'Outfit', sans-serif; }
        .font-mono { font-family: 'JetBrains Mono', monospace; }
    </style>
</head>
<body class="min-h-full flex items-center justify-center bg-gradient-to-br from-slate-100 via-amber-50/30 to-slate-100 p-4 antialiased selection:bg-amber-500 selection:text-white">
    <main class="w-full max-w-lg my-auto text-center">
        <!-- Brand Emblem -->
        <div class="inline-flex w-16 h-16 rounded-2xl bg-gradient-to-tr from-amber-600 via-amber-500 to-yellow-400 items-center justify-center font-black text-2xl text-slate-950 shadow-md shadow-amber-500/20 mb-4">
            {{ config('club.short_name', 'MC') }}
        </div>

        <div class="bg-white/95 border border-slate-200/90 rounded-3xl p-6 sm:p-8 shadow-xl shadow-slate-200/60 backdrop-blur-md space-y-6">
            <!-- Alert Badge -->
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-amber-50 border border-amber-200 text-amber-800 text-xs font-bold uppercase tracking-wider">
                <span class="w-2 h-2 rounded-full bg-amber-500"></span>
                <span>Commercial Feature Gate</span>
            </div>

            <!-- Header -->
            <div>
                <h1 class="text-2xl font-black tracking-tight text-slate-900">
                    {{ $moduleInfo['name'] ?? 'Module Not Licensed' }}
                </h1>
                <p class="text-xs font-semibold uppercase tracking-wider text-amber-600 font-mono mt-1">
                    {{ $moduleInfo['tier'] ?? 'Optional Commercial Module' }}
                </p>
            </div>

            <!-- Description Box -->
            <div class="bg-slate-50 border border-slate-200 rounded-2xl p-4 text-left text-xs text-slate-600 space-y-2">
                <p class="font-medium text-slate-800">
                    {{ $moduleInfo['description'] ?? 'This capability is not enabled in this club installation.' }}
                </p>
                <div class="pt-2 border-t border-slate-200/80 flex items-center justify-between text-[11px] text-slate-500">
                    <span>Installed Edition:</span>
                    <strong class="text-slate-700 font-mono">{{ $licenseInfo['edition'] ?? 'Club OS Standard' }}</strong>
                </div>
                <div class="flex items-center justify-between text-[11px] text-slate-500">
                    <span>Licensee:</span>
                    <strong class="text-slate-700">{{ $licenseInfo['licensee'] ?? config('club.name') }}</strong>
                </div>
            </div>

            <p class="text-xs text-slate-500 leading-relaxed">
                This feature is not included in your club's active subscription license. To activate this module or upgrade your club edition, please contact Skysys software support.
            </p>

            <!-- Actions -->
            <div class="flex flex-col sm:flex-row items-center justify-center gap-3 pt-2">
                <a href="{{ url('/') }}"
                   class="w-full sm:w-auto px-5 py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs shadow-xs transition-all cursor-pointer">
                    &larr; Return to Dashboard
                </a>
                @if(auth()->check() && (auth()->user()->isSuperAdmin() || auth()->user()->hasClubPermission('settings.manage')))
                    <a href="{{ url('/admin/product-licensing') }}"
                       class="w-full sm:w-auto px-5 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 font-extrabold text-xs shadow-xs transition-all cursor-pointer">
                        Manage Product Licenses &rarr;
                    </a>
                @else
                    <a href="https://www.skysysonline.com/"
                       target="_blank"
                       rel="noopener noreferrer"
                       class="w-full sm:w-auto px-5 py-2.5 rounded-xl bg-gradient-to-r from-amber-500 to-yellow-500 hover:from-amber-400 hover:to-yellow-400 text-slate-950 font-extrabold text-xs shadow-md shadow-amber-500/20 transition-all cursor-pointer">
                        Contact Skysys for License &rarr;
                    </a>
                @endif
            </div>
        </div>

        <!-- Footer -->
        <div class="text-center mt-6 text-xs text-slate-500">
            <span>Club OS, Club Management System, powered by </span>
            <a href="https://www.skysysonline.com/" target="_blank" rel="noopener noreferrer" class="font-bold text-amber-600 hover:text-amber-700 hover:underline transition-colors">Skysys</a>
        </div>
    </main>
</body>
</html>
