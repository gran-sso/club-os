@php
    $controller = request()->route()?->getController();
    $sectionTitle = 'CLUB ADMIN';

    if ($controller) {
        if (method_exists($controller, 'getResource')) {
            $resource = $controller::getResource();
            $sectionTitle = strtoupper((string) $resource::getNavigationLabel());
        } elseif (method_exists($controller, 'getNavigationLabel')) {
            $sectionTitle = strtoupper((string) $controller::getNavigationLabel());
        } elseif (method_exists($controller, 'getTitle')) {
            $sectionTitle = strtoupper((string) $controller->getTitle());
        }
    }

    if ($sectionTitle === '' || $sectionTitle === 'DASHBOARD') {
        $sectionTitle = 'ADMIN DASHBOARD';
    }
@endphp

<div id="admin-topbar-section-title"
    class="hidden lg:inline-flex items-center gap-2 px-4 py-1.5 rounded-xl bg-amber-500 text-slate-950 border border-amber-600/50 shadow-xs lg:absolute lg:left-1/2 lg:-translate-x-1/2 pointer-events-none z-10">
    <span class="text-sm" aria-hidden="true">🏛️</span>
    <span class="text-xs xl:text-sm font-black uppercase tracking-wider whitespace-nowrap">{{ $sectionTitle }}</span>
</div>
