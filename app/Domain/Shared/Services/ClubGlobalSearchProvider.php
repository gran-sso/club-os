<?php

namespace App\Domain\Shared\Services;

use BackedEnum;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Collection;
use UnitEnum;

class ClubGlobalSearchProvider implements GlobalSearchProvider
{
    public function getResults(string $query): ?GlobalSearchResults
    {
        $builder = GlobalSearchResults::make();
        $trimmedQuery = trim($query);

        if (blank($trimmedQuery)) {
            return null;
        }

        // 1. Navigation & Operational Screens Quick-Jump
        $navigationResults = $this->getNavigationResults($trimmedQuery);
        if ($navigationResults->isNotEmpty()) {
            $builder->category('Operational Screens & Quick Links', $navigationResults);
        }

        // 2. Query all registered Filament Resources
        $resources = Filament::getResources();

        usort(
            $resources,
            fn (string $a, string $b): int => ($a::getGlobalSearchSort() ?? 50) <=> ($b::getGlobalSearchSort() ?? 50),
        );

        foreach ($resources as $resource) {
            if (! $resource::canGloballySearch()) {
                continue;
            }

            $resourceResults = $resource::getGlobalSearchResults($trimmedQuery);

            if (! $resourceResults->count()) {
                continue;
            }

            $groupName = $resource::getNavigationGroup();
            $groupLabel = match (true) {
                $groupName instanceof HasLabel => $groupName->getLabel(),
                $groupName instanceof BackedEnum => (string) $groupName->value,
                $groupName instanceof UnitEnum => $groupName->name,
                default => $groupName,
            };
            $categoryLabel = $groupLabel
                ? "{$groupLabel} — " . $resource::getPluralModelLabel()
                : $resource::getPluralModelLabel();

            $builder->category($categoryLabel, $resourceResults);
        }

        return $builder;
    }

    /**
     * Match query against club navigation pages and core operational screens.
     *
     * @return Collection<int, GlobalSearchResult>
     */
    protected function getNavigationResults(string $query): Collection
    {
        $normalized = strtolower($query);

        if (strlen($normalized) < 2) {
            return collect();
        }

        $screens = [
            [
                'title' => '⚡ Counter POS Terminal (Live Billing & Fast Orders)',
                'url' => route('pos'),
                'details' => ['Section' => 'Commercial & Billing', 'Action' => 'Open Counter POS'],
                'keywords' => ['pos', 'counter', 'billing', 'sale', 'fast sale', 'quick sale', 'till', 'cashier', 'order', 'token'],
                'visible' => fn (): bool => LicenseManager::isActive('pos_counter')
                    && ($user = auth()->user())
                    && ! $user->isSuperAdmin()
                    && $user->hasClubPermission('counter.operate'),
            ],
            [
                'title' => '🏨 ' . \App\Domain\Tariff\Models\Facility::roomRackLabel() . ' (Room Status & Cleaning)',
                'url' => url('/admin/room-rack'),
                'details' => ['Section' => 'Operations & Front Desk', 'Action' => 'View ' . \App\Domain\Tariff\Models\Facility::roomRackLabel()],
                'keywords' => ['guest rooms', 'accommodation deck', 'deck', 'room rack', 'room', 'rack', 'accommodation', 'hotel', 'deluxe', 'housekeeping', 'cleaning', 'rooms'],
                'visible' => fn (): bool => LicenseManager::isActive('lodging')
                    && (bool) auth()->user()?->hasClubPermission('rooms.view_rack'),
            ],
            [
                'title' => '🏛️ Halls & Event Venues (Banquet & Party Bookings)',
                'url' => url('/admin/hall-schedule'),
                'details' => ['Section' => 'Operations & Front Desk', 'Action' => 'Manage Hall & Function Bookings'],
                'keywords' => ['hall', 'banquet', 'party', 'wedding', 'event', 'venue', 'function', 'hall booking', 'auditorium'],
                'visible' => fn (): bool => LicenseManager::isActive('lodging')
                    && (bool) auth()->user()?->hasAnyClubPermission(['halls.view_schedule', 'rooms.view_rack']),
            ],
            [
                'title' => '🏸 Badminton Court Schedule (Hourly Slots & Matrix)',
                'url' => url('/admin/court-schedule'),
                'details' => ['Section' => 'Operations & Front Desk', 'Action' => 'View Court Schedule'],
                'keywords' => ['court', 'badminton', 'schedule', 'court schedule', 'slots', 'arena', 'sports'],
                'visible' => fn (): bool => LicenseManager::isActive('sports')
                    && (bool) auth()->user()?->hasClubPermission('courts.view_schedule'),
            ],
            [
                'title' => '📊 Executive Reporting Hub (Department P&L, Sales & Audits)',
                'url' => url('/admin/financial-reports'),
                'details' => ['Section' => 'Finance & Audit Ledger', 'Action' => 'Open 8 Core Reports'],
                'keywords' => ['report', 'reports', 'financial reports', 'p&l', 'profit', 'loss', 'statement', 'sales report', 'audit', 'income', 'expenditure', 'contractor settlement report', 'drawer reconciliation'],
                'visible' => fn (): bool => LicenseManager::isActive('accounting')
                    && (bool) auth()->user()?->hasClubPermission('reports.view'),
            ],
            [
                'title' => '🪪 Facility Check-In & Card Desk (Pool, Gym, Court, Card Room)',
                'url' => url('/admin/facility-check-in'),
                'details' => ['Section' => 'Operations & Front Desk', 'Action' => 'Tap Card / Admit Member'],
                'keywords' => ['facility', 'check in', 'pool', 'swimming pool', 'gym', 'card room', 'rfid', 'tap card', 'gate'],
                'visible' => fn (): bool => (LicenseManager::isActive('sports') || LicenseManager::isActive('hardware_access'))
                    && (bool) auth()->user()?->hasClubPermission('facilities.check_in'),
            ],
            [
                'title' => '⚙️ Club System Settings (Bylaws, GSTIN & Identity)',
                'url' => url('/admin/settings'),
                'details' => ['Section' => 'System & Access Control', 'Action' => 'Configure Club Profile & Policies'],
                'keywords' => ['settings', 'config', 'system settings', 'bylaws', 'club profile', 'gstin', 'address', 'policies', 'rules'],
                'visible' => fn (): bool => (bool) auth()->user()?->hasClubPermission('settings.manage'),
            ],
            [
                'title' => '📡 Tally & Gate Devices (Status & Sync)',
                'url' => url('/admin/integration-status'),
                'details' => ['Section' => 'Audit & System', 'Action' => 'Check Tally Sync & Devices'],
                'keywords' => ['integration', 'status', 'hardware', 'tally', 'tally prime', 'turnstile', 'biometric', 'rfid', 'thermal printer', 'diagnostics'],
                'visible' => fn (): bool => (LicenseManager::isActive('tally_bridge') || LicenseManager::isActive('hardware_access'))
                    && (bool) auth()->user()?->hasAnyClubPermission(['integrations.view', 'integrations.manage']),
            ],
            [
                'title' => (! LicenseManager::isActive('accounting') && LicenseManager::isActive('pos_counter'))
                    ? '🏷️ Expense Categories (Petty Cash & Operating Heads)'
                    : '⚖️ Chart of Accounts & Expense Heads (GL Ledgers & 5000-Series)',
                'url' => url('/admin/accounts'),
                'details' => [
                    'Section' => (! LicenseManager::isActive('accounting') && LicenseManager::isActive('pos_counter')) ? 'Club Master Setup' : 'Finance & Audit Ledger',
                    'Action' => 'Manage Expense Categories',
                ],
                'keywords' => ['account', 'accounts', 'chart of accounts', 'coa', 'gl', 'ledger', 'expense head', 'expense heads', 'expense category', 'petty cash', '5000', '5100', 'kseb', 'electricity', 'diesel', 'generator', 'maintenance'],
                'visible' => fn (): bool => (LicenseManager::isActive('accounting') || LicenseManager::isActive('pos_counter'))
                    && (bool) auth()->user()?->hasAnyClubPermission(['accounts.view', 'accounts.manage']),
            ],
            [
                'title' => '🛡️ Staff & User Access Control (Staff Accounts & Overrides)',
                'url' => url('/admin/users'),
                'details' => ['Section' => 'System & Access Control', 'Action' => 'Manage Staff Users'],
                'keywords' => ['user', 'users', 'staff', 'employee', 'password', 'deactivate'],
                'visible' => fn (): bool => (bool) auth()->user()?->hasClubPermission('users.manage'),
            ],
            [
                'title' => '🔐 Roles & Form Access Matrix (Control Screen Permissions)',
                'url' => url('/admin/roles'),
                'details' => ['Section' => 'System & Access Control', 'Action' => 'Configure Role Form Access'],
                'keywords' => ['role', 'roles', 'permission', 'permissions', 'access control', 'rbac', 'form access', 'matrix'],
                'visible' => fn (): bool => (bool) auth()->user()?->hasClubPermission('users.manage'),
            ],
            [
                'title' => '📖 Help (User Guide, Cashier Shortcuts & Operating Manual)',
                'url' => url('/admin/help'),
                'details' => ['Section' => 'User Guide & Help', 'Action' => 'Open System Help'],
                'keywords' => ['help', 'manual', 'guide', 'shortcuts', 'how to', 'sop', 'cashier guide', 'user guide', 'faq', 'support'],
            ],
        ];

        return collect($screens)
            ->filter(function (array $screen) use ($normalized): bool {
                if (isset($screen['visible']) && is_callable($screen['visible']) && ! call_user_func($screen['visible'])) {
                    return false;
                }

                if (str_contains(strtolower($screen['title']), $normalized)) {
                    return true;
                }

                foreach ($screen['keywords'] as $keyword) {
                    if (str_contains($keyword, $normalized) || str_contains($normalized, $keyword)) {
                        return true;
                    }
                }

                return false;
            })
            ->map(fn (array $screen): GlobalSearchResult => new GlobalSearchResult(
                title: $screen['title'],
                url: $screen['url'],
                details: $screen['details'],
            ))
            ->values();
    }
}

