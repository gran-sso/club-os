<?php

namespace App\Domain\Shared\Services;

use App\Domain\Membership\Models\Member;
use App\Models\User;
use Filament\Facades\Filament;

class UserLandingService
{
    /**
     * Resolve the default post-login landing URL for a club staff user.
     */
    public function resolveHomeUrlForUser(User $user): string
    {
        if ($user->isSuperAdmin() || $user->hasAnyClubPermission([
            'users.manage',
            'reports.view',
            'journals.view',
            'expenses.view',
            'bills.view',
        ])) {
            return Filament::getPanel('admin')?->getUrl() ?? url('/admin');
        }

        if ($user->hasAnyRole(['reception', 'Reception'])) {
            if (LicenseManager::isActive('lodging') && $user->hasClubPermission('rooms.view_rack')) {
                return url('/admin/room-rack');
            }

            if (LicenseManager::isActive('sports') && $user->hasClubPermission('courts.view_schedule')) {
                return url('/admin/court-schedule');
            }

            if (LicenseManager::isActive('pos_counter') && $user->hasClubPermission('counter.operate')) {
                return route('pos');
            }
        }

        if ($user->hasAnyRole(['cashier', 'Cashier']) || $user->hasClubPermission('counter.operate')) {
            if (LicenseManager::isActive('pos_counter') && $user->hasClubPermission('counter.operate')) {
                return route('pos');
            }

            if (LicenseManager::isActive('lodging') && $user->hasClubPermission('rooms.view_rack')) {
                return url('/admin/room-rack');
            }

            if (LicenseManager::isActive('sports') && $user->hasClubPermission('courts.view_schedule')) {
                return url('/admin/court-schedule');
            }
        }

        if ($user->hasAnyRole(['waiter', 'Waiter']) || $user->hasClubPermission('pos.take_orders')) {
            if (LicenseManager::isActive('pos_counter') && $user->hasClubPermission('pos.take_orders')) {
                return route('waiter.orders');
            }
        }

        if ($user->hasAnyRole(['housekeeping', 'Housekeeping']) || $user->hasClubPermission('rooms.housekeeping')) {
            if (LicenseManager::isActive('lodging') && $user->hasClubPermission('rooms.housekeeping')) {
                return url('/admin/housekeeping');
            }
        }

        $adminPanel = Filament::getPanel('admin');

        if ($adminPanel && $user->canAccessPanel($adminPanel)) {
            if (LicenseManager::isActive('lodging') && $user->hasClubPermission('rooms.view_rack')) {
                return url('/admin/room-rack');
            }

            if (LicenseManager::isActive('sports') && $user->hasClubPermission('courts.view_schedule')) {
                return url('/admin/court-schedule');
            }

            return $adminPanel->getUrl();
        }

        return route('pos');
    }

    /**
     * Resolve the default post-login landing URL for an authenticated club member.
     */
    public function resolveHomeUrlForMember(?Member $member = null): string
    {
        return route('member.dashboard');
    }
}

