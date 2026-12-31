<?php

namespace App\Filament\Pages;

use App\Domain\Access\Models\AccessAuthorization;
use App\Domain\Billing\Models\Shift;
use App\Domain\Facility\Models\FacilityUsage;
use App\Domain\Facility\Services\FacilityUsageService;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Facility;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class FacilityCheckInPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static string|\UnitEnum|null $navigationGroup = 'Operations & Front Desk';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Facility Check-In & Card Desk';

    protected static ?string $title = 'Facility Check-In & Card Desk';

    protected static ?string $slug = 'facility-check-in';

    protected string $view = 'filament.pages.facility-check-in';

    public ?int $selectedFacilityId = null;

    public string $scanInput = '';

    public ?int $selectedMemberId = null;

    public string $tenderMode = 'prepaid';

    public ?int $shiftId = null;

    public ?array $previewResult = null;

    public ?array $lastActionResult = null;

    public ?string $errorBanner = null;

    public static function canAccess(): bool
    {
        if (! LicenseManager::isActive('sports') && ! LicenseManager::isActive('hardware_access')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('facilities.check_in'));
    }

    public function mount(): void
    {
        $this->selectedFacilityId = Facility::whereIn('type', ['swimming_pool', 'court', 'gym', 'card_room'])
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');
        $this->shiftId = Shift::where('status', 'open')->value('id');
    }

    public function updatedSelectedFacilityId(): void
    {
        $this->refreshPreview();
    }

    public function updatedSelectedMemberId(): void
    {
        $this->refreshPreview();
    }

    public function scanCardToken(string $rawToken): void
    {
        $extracted = app(\App\Domain\Access\Services\MemberGateTokenService::class)->extractToken($rawToken);
        $this->scanInput = $extracted ?? trim($rawToken);
        $this->lookupToken();
    }

    public function lookupToken(): void
    {
        $this->errorBanner = null;
        $this->lastActionResult = null;

        if (trim($this->scanInput) === '') {
            $this->previewResult = null;

            return;
        }

        $usageService = app(FacilityUsageService::class);
        $resolved = $usageService->resolveToken(cardOrPassToken: $this->scanInput);

        if ($resolved['type'] === 'denied') {
            $this->selectedMemberId = null;
            $this->previewResult = null;
            $this->errorBanner = $resolved['reason'] ?? 'Token not recognized.';

            return;
        }

        if ($resolved['type'] === 'guest_pass') {
            $pass = $resolved['guest_pass'];
            $this->selectedMemberId = null;
            $this->previewResult = [
                'type' => 'guest_pass',
                'allowed' => $pass->isValidForEntry(),
                'holder_name' => $pass->guest?->name ?? 'Guest',
                'pass_code' => $pass->pass_code,
                'facility_code' => $pass->facility_code,
                'charge_paise' => 0,
                'settlement_source' => 'guest_pass',
                'reason' => $pass->isValidForEntry() ? 'Active guest pass ready for check-in.' : "Guest pass is {$pass->status->value} or expired.",
            ];

            return;
        }

        /** @var Member $member */
        $member = $resolved['member'];
        $this->selectedMemberId = $member->id;
        $this->refreshPreview();
    }

    public function refreshPreview(): void
    {
        $this->errorBanner = null;
        if (! $this->selectedFacilityId || ! $this->selectedMemberId) {
            $this->previewResult = null;

            return;
        }

        $facility = Facility::find($this->selectedFacilityId);
        $member = Member::with(['person', 'wallet'])->find($this->selectedMemberId);
        if (! $facility || ! $member) {
            $this->previewResult = null;

            return;
        }

        $preview = app(FacilityUsageService::class)->previewUsage($facility, $member);
        $this->previewResult = array_merge($preview, [
            'type' => 'member',
            'holder_name' => $member->name,
            'membership_number' => $member->membership_number,
            'facility_name' => $facility->name,
            'billing_mode' => $facility->billingModeLabel(),
        ]);
    }

    public function admitEntry(): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('facilities.check_in'), 403);
        $this->errorBanner = null;
        $this->lastActionResult = null;

        if (! $this->selectedFacilityId) {
            $this->errorBanner = 'Select a target facility first.';

            return;
        }

        $member = $this->selectedMemberId ? Member::find($this->selectedMemberId) : null;
        $token = trim($this->scanInput) !== '' ? trim($this->scanInput) : null;

        if (! $member && ! $token) {
            $this->errorBanner = 'Tap an RFID card, enter a Guest Pass code, or select a Member.';

            return;
        }

        $tender = TenderType::tryFrom($this->tenderMode) ?? TenderType::PREPAID;
        $shift = $this->shiftId ? Shift::find($this->shiftId) : null;
        $usageService = app(FacilityUsageService::class);

        try {
            $authResult = $usageService->checkAndAuthorizeEntry(
                facilityIdentifier: $this->selectedFacilityId,
                cardOrPassToken: $token,
                explicitMember: $member,
                isAttended: true,
                attendedTenderType: $tender,
                shift: $shift,
                staffUser: auth()->user(),
            );

            if (! ($authResult['authorized'] ?? false)) {
                $this->refreshPreview();
                $this->lastActionResult = null;
                $this->errorBanner = $authResult['reason'] ?? 'Access denied.';

                return;
            }

            if (! ($authResult['deduplicated'] ?? false) && ! empty($authResult['authorization_code'])) {
                $usageService->recordAuthorizationOutcome(
                    authorizationCode: (string) $authResult['authorization_code'],
                    outcome: AccessAuthorization::OUTCOME_GRANTED,
                    deviceIdentifier: 'RECEPTION-CARD-DESK',
                );
            }

            $this->lastActionResult = $authResult;
            $this->refreshPreview();

            Notification::make()
                ->title('Entry Granted & Logged')
                ->body((string) ($authResult['reason'] ?? 'Facility usage recorded.'))
                ->success()
                ->send();
        } catch (\Throwable $e) {
            $this->errorBanner = $e->getMessage();
        }
    }

    public function retryFailedAuth(int $authId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('facilities.check_in'), 403);
        try {
            $auth = AccessAuthorization::findOrFail($authId);
            $usageService = app(FacilityUsageService::class);
            $retried = $usageService->retryFailedAuthorization($auth, allowExpired: $auth->outcome === AccessAuthorization::OUTCOME_EXPIRED);
            $usageService->recordAuthorizationOutcome($retried->authorization_code, AccessAuthorization::OUTCOME_GRANTED, deviceIdentifier: 'DESK-RETRY');

            Notification::make()
                ->title('Gate Retry Granted')
                ->body("Authorization {$retried->authorization_code} retried and marked granted with zero second charge.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Retry Failed')->body($e->getMessage())->danger()->send();
        }
    }

    public function reverseFailedAuth(int $authId): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('facilities.check_in'), 403);
        try {
            $auth = AccessAuthorization::findOrFail($authId);
            $reversed = app(FacilityUsageService::class)->reverseFailedAuthorization(
                $auth,
                auth()->user(),
                'Gate failed to open; reversed at Facility Desk'
            );

            Notification::make()
                ->title('Charge Reversed & Refunded')
                ->body("Authorization {$reversed->authorization_code} reversed.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Reversal Blocked')->body($e->getMessage())->danger()->send();
        }
    }

    public function resolveUnknownAuth(int $authId, string $resolution): void
    {
        abort_unless((bool) auth()->user()?->hasClubPermission('facilities.check_in'), 403);
        try {
            $auth = AccessAuthorization::findOrFail($authId);
            app(FacilityUsageService::class)->resolveUnknownOutcome(
                $auth,
                $resolution,
                auth()->user(),
                'Supervisor verification at Facility Desk'
            );

            Notification::make()
                ->title('Unknown Gate Outcome Resolved')
                ->body("Authorization {$auth->authorization_code} updated ({$resolution}).")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Resolution Failed')->body($e->getMessage())->danger()->send();
        }
    }

    public function getViewData(): array
    {
        return [
            'facilities' => Facility::whereIn('type', ['swimming_pool', 'court', 'gym', 'card_room'])
                ->where('is_active', true)
                ->orderBy('type')
                ->orderBy('name')
                ->get(),
            'openShifts' => Shift::with('counter')->where('status', 'open')->get(),
            'pendingExceptions' => AccessAuthorization::with(['facility', 'member.person', 'facilityUsage'])
                ->where(function ($q) {
                    $q->whereIn('outcome', [
                        AccessAuthorization::OUTCOME_GATE_FAILED,
                        AccessAuthorization::OUTCOME_UNKNOWN,
                        AccessAuthorization::OUTCOME_EXPIRED,
                    ])->orWhere(function ($timedOut) {
                        $timedOut->where('outcome', AccessAuthorization::OUTCOME_ISSUED)
                            ->where('expires_at', '<=', now());
                    });
                })
                ->latest('id')
                ->limit(25)
                ->get(),
            'recentUsages' => FacilityUsage::with(['facility', 'member.person', 'guest.person'])
                ->latest('used_at')
                ->limit(15)
                ->get(),
        ];
    }
}
