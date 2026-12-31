<?php

namespace App\Domain\Facility\Services;

use App\Domain\Access\Models\AccessAuthorization;
use App\Domain\Access\Models\AccessEvent;
use App\Domain\Access\Models\BiometricEnrollment;
use App\Domain\Access\Models\DeviceMapping;
use App\Domain\Access\Models\GuestPass;
use App\Domain\Access\Services\MemberGateTokenService;
use App\Domain\Billing\Models\Shift;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Facility\Models\CourtBooking;
use App\Domain\Facility\Models\FacilityUsage;
use App\Domain\Finance\Services\PeriodClosingService;
use App\Domain\Membership\Models\Card;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Services\CardService;
use App\Domain\Prepaid\Models\WalletAccount;
use App\Domain\Shared\Enums\CardStatus;
use App\Domain\Shared\Enums\MemberStatus;
use App\Domain\Shared\Enums\PassStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\InsufficientFundsException;
use App\Domain\Shared\Exceptions\ShiftNotOpenException;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Shared\Services\BusinessDateService;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class FacilityUsageService
{
    public const DEFAULT_AUTH_TTL_SECONDS = 60;

    public const DEFAULT_RESCAN_COOLDOWN_SECONDS = 15;

    public function __construct(
        protected SubscriptionService $subscriptionService,
        protected BillingService $billingService,
        protected CardService $cardService,
    ) {}

    /**
     * Resolve an active Facility by ID, code, or facility_code alias (e.g. 'badminton' -> type 'court').
     */
    public function resolveFacility(int|string $facilityIdentifier): Facility
    {
        if (is_int($facilityIdentifier) || ctype_digit((string) $facilityIdentifier)) {
            $facility = Facility::find((int) $facilityIdentifier);
            if ($facility && $facility->is_active) {
                return $facility;
            }
        }

        $code = trim((string) $facilityIdentifier);
        $byCode = Facility::where('code', $code)->where('is_active', true)->first();
        if ($byCode) {
            return $byCode;
        }

        $type = $this->normalizeFacilityType($code);
        $byType = Facility::where('type', $type)->where('is_active', true)->orderBy('id')->first();
        if ($byType) {
            return $byType;
        }

        throw new InvalidArgumentException("No active facility found matching '{$facilityIdentifier}'.");
    }

    public function normalizeFacilityCode(Facility $facility): string
    {
        return match ($facility->type) {
            'court' => 'badminton',
            'swimming_pool' => 'swimming_pool',
            'gym' => 'gym',
            'card_room' => 'card_room',
            'bar' => 'bar',
            default => (string) $facility->type,
        };
    }

    private function normalizeFacilityType(string $facilityCode): string
    {
        return match (strtolower(trim($facilityCode))) {
            'badminton', 'court' => 'court',
            'swimming_pool', 'pool' => 'swimming_pool',
            'gym' => 'gym',
            'card_room', 'bar_card_room' => 'card_room',
            'bar' => 'bar',
            default => strtolower(trim($facilityCode)),
        };
    }

    /**
     * Resolve the authoritative tariff and tax-inclusive charge in integer paise for a facility.
     *
     * @return array{tariff: ?Tariff, gross_paise: int, tax_percent: float, net_paise: int, department_code: string}
     */
    public function resolveFacilityTariffPricing(Facility $facility, ?Tariff $overrideTariff = null): array
    {
        $facilityCode = $this->normalizeFacilityCode($facility);
        $departmentCode = in_array($facilityCode, ['badminton', 'swimming_pool', 'gym'], true)
            ? 'sports'
            : 'card_room';

        $tariff = $overrideTariff ?: $facility->defaultTariff;

        if (! $tariff) {
            $fallbackCodes = match ($facilityCode) {
                'badminton' => ['GUEST-SPORTS-DAY', 'GUEST-BADMINTON-ENTRY'],
                'swimming_pool' => ['GUEST-POOL-ENTRY'],
                'gym' => ['GUEST-GYM-ENTRY', 'GUEST-SPORTS-DAY'],
                'card_room', 'bar' => ['GUEST-BAR-ENTRY'],
                default => [],
            };

            foreach ($fallbackCodes as $code) {
                $tariff = Tariff::where('code', $code)->where('is_active', true)->first();
                if ($tariff) {
                    break;
                }
            }
        }

        if (! $tariff) {
            return [
                'tariff' => null,
                'gross_paise' => 0,
                'tax_percent' => 0.0,
                'net_paise' => 0,
                'department_code' => $departmentCode,
            ];
        }

        $grossPaise = (int) $tariff->rate_paise;
        $taxPercent = (float) ($tariff->tax_percent ?? 0);
        $taxPaise = (int) round(($grossPaise * $taxPercent) / 100);

        return [
            'tariff' => $tariff,
            'gross_paise' => $grossPaise,
            'tax_percent' => $taxPercent,
            'net_paise' => $grossPaise + $taxPaise,
            'department_code' => $tariff->department_code ?: $departmentCode,
        ];
    }

    /**
     * Resolve a scanned token (card UID, biometric device_user_id, or guest pass code) to Member or GuestPass.
     *
     * @return array{type: string, member?: Member, card?: Card, guest_pass?: GuestPass, biometric?: BiometricEnrollment, reason?: string}
     */
    public function resolveToken(
        ?string $cardOrPassToken = null,
        ?string $biometricUserId = null,
        ?int $deviceMappingId = null,
        ?Member $explicitMember = null
    ): array {
        if ($explicitMember !== null) {
            return ['type' => 'member', 'member' => $explicitMember];
        }

        if ($biometricUserId !== null && trim($biometricUserId) !== '') {
            $bioId = trim($biometricUserId);
            $enrollment = BiometricEnrollment::with(['person.member.wallet'])
                ->where('device_user_id', $bioId)
                ->where('is_active', true)
                ->when($deviceMappingId !== null, function ($q) use ($deviceMappingId) {
                    $q->where(function ($sub) use ($deviceMappingId) {
                        $sub->where('device_mapping_id', $deviceMappingId)->orWhereNull('device_mapping_id');
                    });
                })
                ->first();

            if (! $enrollment) {
                return ['type' => 'denied', 'reason' => "Biometric ID '{$bioId}' is not enrolled or inactive."];
            }

            $member = $enrollment->person?->member;
            if (! $member) {
                return ['type' => 'denied', 'reason' => "Biometric ID '{$bioId}' is not linked to an active club member."];
            }

            return ['type' => 'member', 'member' => $member, 'biometric' => $enrollment];
        }

        $token = trim((string) $cardOrPassToken);
        if ($token === '') {
            return ['type' => 'denied', 'reason' => 'Missing card UID, biometric user ID, or guest pass code.'];
        }

        $gateTokenService = app(MemberGateTokenService::class);
        if ($gateTokenService->extractToken($token) !== null) {
            $verified = $gateTokenService->verifyToken($token);
            if (! $verified['valid'] || ! ($verified['member'] instanceof Member)) {
                return ['type' => 'denied', 'reason' => $verified['reason'] ?? 'Invalid or expired digital gate pass.'];
            }

            return [
                'type' => 'member',
                'member' => $verified['member'],
                'card' => $verified['card'],
                'qr_gate_token' => true,
            ];
        }

        $parsedCard = $this->cardService->findCard($token);
        if ($parsedCard) {
            if ($parsedCard->status !== CardStatus::ACTIVE) {
                return ['type' => 'denied', 'reason' => "Card {$parsedCard->card_number} is {$parsedCard->status->value}."];
            }

            if ($parsedCard->cardable instanceof Member) {
                return ['type' => 'member', 'member' => $parsedCard->cardable, 'card' => $parsedCard];
            }

            return ['type' => 'denied', 'reason' => "Card {$parsedCard->card_number} is not assigned to a club member."];
        }

        $pass = GuestPass::with(['guest.person'])->where('pass_code', $token)->first();
        if ($pass) {
            return ['type' => 'guest_pass', 'guest_pass' => $pass];
        }

        return ['type' => 'denied', 'reason' => 'Unrecognized card UID or guest pass code.'];
    }

    /**
     * Evaluate facility eligibility & preview charge without mutating database state.
     *
     * @return array<string, mixed>
     */
    public function previewUsage(
        Facility $facility,
        Member $member,
        ?Carbon $at = null,
        ?CourtBooking $courtBooking = null
    ): array {
        $now = $at ? $at->copy() : now();
        $facilityCode = $this->normalizeFacilityCode($facility);

        if (! $member->isActive($now)) {
            return [
                'allowed' => false,
                'reason' => $member->status !== MemberStatus::ACTIVE
                    ? "Member #{$member->membership_number} standing is {$member->status->value}."
                    : "Member #{$member->membership_number} club membership has expired.",
                'charge_paise' => 0,
                'settlement_source' => null,
                'wallet_balance_paise' => (int) ($member->wallet?->getAvailablePaise() ?? 0),
            ];
        }

        // 1. Pre-paid or plan-covered court booking for today prevents booking + check-in double charging
        $matchedBooking = $courtBooking ?: $this->findCheckInCourtBooking($facility, $member, $now);
        if ($matchedBooking) {
            if ($courtBooking !== null) {
                $this->validateCourtBookingForCheckIn($matchedBooking, $facility, $member, $now);
            }
            if ($matchedBooking->isPaidOrPlanCovered()) {
                return [
                    'allowed' => true,
                    'reason' => "Covered by confirmed court booking {$matchedBooking->booking_number}.",
                    'charge_paise' => 0,
                    'settlement_source' => 'court_booking_prepaid',
                    'court_booking' => $matchedBooking,
                    'wallet_balance_paise' => (int) ($member->wallet?->getAvailablePaise() ?? 0),
                ];
            }
        }

        // 2. Free with club membership
        if ($facility->billing_mode === Facility::BILLING_FREE_WITH_MEMBERSHIP) {
            return [
                'allowed' => true,
                'reason' => 'Included with active club membership.',
                'charge_paise' => 0,
                'settlement_source' => 'included_membership',
                'wallet_balance_paise' => (int) ($member->wallet?->getAvailablePaise() ?? 0),
            ];
        }

        // 3. Check active subscription for subscription_only or hybrid facilities
        if (in_array($facility->billing_mode, [Facility::BILLING_SUBSCRIPTION_ONLY, Facility::BILLING_HYBRID], true)) {
            $entitlement = $this->subscriptionService->checkEntitlement($member, $facilityCode, $now);
            if ($entitlement['is_plan_covered'] ?? false) {
                return [
                    'allowed' => true,
                    'reason' => $entitlement['message'] ?? 'Covered by active subscription.',
                    'charge_paise' => 0,
                    'settlement_source' => 'subscription',
                    'subscription' => $entitlement['subscription'] ?? null,
                    'wallet_balance_paise' => (int) ($member->wallet?->getAvailablePaise() ?? 0),
                ];
            }

            if ($facility->billing_mode === Facility::BILLING_SUBSCRIPTION_ONLY) {
                return [
                    'allowed' => false,
                    'reason' => "Facility '{$facility->name}' requires an active {$facilityCode} subscription.",
                    'charge_paise' => 0,
                    'settlement_source' => null,
                    'wallet_balance_paise' => (int) ($member->wallet?->getAvailablePaise() ?? 0),
                ];
            }
        }

        // 4. Pay-per-use wallet/attended tariff
        $pricing = $this->resolveFacilityTariffPricing($facility);
        $walletBalance = (int) ($member->wallet?->getAvailablePaise() ?? 0);

        return [
            'allowed' => $pricing['net_paise'] >= 0,
            'reason' => $pricing['net_paise'] > 0
                ? 'Pay-per-use tariff applicable.'
                : 'Zero-fee facility access.',
            'charge_paise' => $pricing['net_paise'],
            'tariff' => $pricing['tariff'],
            'department_code' => $pricing['department_code'],
            'settlement_source' => 'wallet_pay_per_use',
            'wallet_balance_paise' => $walletBalance,
            'has_sufficient_wallet' => $walletBalance >= $pricing['net_paise'],
        ];
    }

    /**
     * Atomically validate eligibility, debit wallet (if chargeable), and issue a single-use AccessAuthorization.
     * Enforces idempotency keys and duplicate-scan cooldown protection to prevent double charges.
     *
     * @return array<string, mixed>
     */
    public function checkAndAuthorizeEntry(
        int|string $facilityIdentifier,
        ?string $cardOrPassToken = null,
        ?string $biometricUserId = null,
        ?Member $explicitMember = null,
        ?DeviceMapping $device = null,
        ?string $idempotencyKey = null,
        bool $isAttended = false,
        ?TenderType $attendedTenderType = null,
        ?Shift $shift = null,
        ?User $staffUser = null,
        ?CourtBooking $courtBooking = null,
        ?Tariff $overrideTariff = null,
    ): array {
        $facility = $this->resolveFacility($facilityIdentifier);
        $facilityCode = $this->normalizeFacilityCode($facility);

        if (! $isAttended && $attendedTenderType !== null && $attendedTenderType !== TenderType::PREPAID) {
            throw new UnauthorizedActionException('Unattended facility access only accepts prepaid member wallets, active subscriptions, or pre-paid passes.');
        }

        $tenderType = $attendedTenderType ?? TenderType::PREPAID;
        if (! $isAttended) {
            $tenderType = TenderType::PREPAID;
        }

        $key = $idempotencyKey ? trim($idempotencyKey) : ('fac_use_' . Str::uuid());

        return DB::transaction(function () use (
            $facility,
            $facilityCode,
            $cardOrPassToken,
            $biometricUserId,
            $explicitMember,
            $device,
            $key,
            $isAttended,
            $tenderType,
            $shift,
            $staffUser,
            $courtBooking,
            $overrideTariff
        ) {
            // 1. Exact idempotency check prevents duplicate retries
            $existingAuth = AccessAuthorization::with(['facilityUsage', 'member.wallet'])
                ->where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();

            if ($existingAuth && $existingAuth->facilityUsage) {
                return $this->formatAuthorizationResult($existingAuth, $existingAuth->facilityUsage, deduplicated: true);
            }

            // Lock facility row
            /** @var Facility $lockedFacility */
            $lockedFacility = Facility::whereKey($facility->id)->lockForUpdate()->firstOrFail();
            if (! $lockedFacility->is_active) {
                $this->logDeniedEvent(null, null, $lockedFacility, $cardOrPassToken ?: $biometricUserId, $device, 'Facility is currently inactive.');

                return ['authorized' => false, 'reason' => "Facility {$lockedFacility->name} is inactive."];
            }

            $now = now();

            // 2. Resolve identity token
            $resolved = $this->resolveToken($cardOrPassToken, $biometricUserId, $device?->id, $explicitMember);
            if ($resolved['type'] === 'denied') {
                $this->logDeniedEvent(null, null, $lockedFacility, $cardOrPassToken ?: $biometricUserId, $device, $resolved['reason']);

                return ['authorized' => false, 'reason' => $resolved['reason']];
            }

            // 3. Guest Pass Branch
            if ($resolved['type'] === 'guest_pass') {
                /** @var GuestPass $pass */
                $pass = GuestPass::with(['guest.person'])->whereKey($resolved['guest_pass']->id)->lockForUpdate()->firstOrFail();

                $matchesFacility = $pass->facility_code === 'all'
                    || $pass->facility_code === $facilityCode
                    || ($facilityCode === 'card_room' && $pass->facility_code === 'bar_card_room');

                if (! $matchesFacility) {
                    $reason = "Guest pass {$pass->pass_code} is not valid for {$facilityCode}.";
                    $this->logDeniedEvent($pass->guest?->person_id, $pass, $lockedFacility, $pass->pass_code, $device, $reason);

                    return ['authorized' => false, 'reason' => $reason];
                }

                if (! $pass->isValidForEntry()) {
                    $reason = "Guest pass {$pass->pass_code} is {$pass->status->value} or expired.";
                    $this->logDeniedEvent($pass->guest?->person_id, $pass, $lockedFacility, $pass->pass_code, $device, $reason);

                    return ['authorized' => false, 'reason' => $reason];
                }

                // Count all active open authorizations across ALL facilities so concurrent scans cannot exceed remaining entries
                $openCount = AccessAuthorization::where('guest_pass_id', $pass->id)
                    ->where('outcome', AccessAuthorization::OUTCOME_ISSUED)
                    ->where('expires_at', '>', $now)
                    ->lockForUpdate()
                    ->count();

                if ((int) $pass->max_entries > 0 && ((int) $pass->entry_count + $openCount) >= (int) $pass->max_entries) {
                    $reason = "Guest pass {$pass->pass_code} has no remaining capacity (used: {$pass->entry_count}, pending open: {$openCount}, max: {$pass->max_entries}).";
                    $this->logDeniedEvent($pass->guest?->person_id, $pass, $lockedFacility, $pass->pass_code, $device, $reason);

                    return ['authorized' => false, 'reason' => $reason];
                }

                $usage = FacilityUsage::create([
                    'usage_number' => $this->nextUsageNumber(),
                    'facility_id' => $lockedFacility->id,
                    'facility_code' => $facilityCode,
                    'guest_id' => $pass->guest_id,
                    'guest_pass_id' => $pass->id,
                    'billing_mode_snapshot' => (string) $lockedFacility->billing_mode,
                    'settlement_source' => 'guest_pass',
                    'charge_paise' => 0,
                    'status' => 'authorized',
                    'idempotency_key' => $key,
                    'used_at' => $now,
                    'created_by_user_id' => $staffUser?->id ?? auth()->id(),
                    'notes' => "Guest pass {$pass->pass_code}",
                ]);

                $auth = $this->issueSingleUseAuthorization(
                    usage: $usage,
                    facility: $lockedFacility,
                    facilityCode: $facilityCode,
                    personId: $pass->guest?->person_id,
                    memberId: null,
                    guestPassId: $pass->id,
                    device: $device,
                    cardNumber: $pass->pass_code,
                    biometricUserId: null,
                    idempotencyKey: $key,
                );

                return $this->formatAuthorizationResult($auth, $usage);
            }

            // 4. Club Member Branch (lock member & wallet upfront for concurrency safety)
            /** @var Member $lockedMember */
            $lockedMember = Member::with(['person', 'wallet'])->whereKey($resolved['member']->id)->lockForUpdate()->firstOrFail();

            if (! $lockedMember->isActive($now)) {
                $reason = $lockedMember->status !== MemberStatus::ACTIVE
                    ? "Membership #{$lockedMember->membership_number} is {$lockedMember->status->value}."
                    : "Membership #{$lockedMember->membership_number} has expired.";
                $this->logDeniedEvent($lockedMember->person_id, null, $lockedFacility, $cardOrPassToken ?: $biometricUserId, $device, $reason);

                return ['authorized' => false, 'reason' => $reason];
            }

            // Duplicate-scan cooldown check (prevents double charge if member taps twice rapidly)
            $cooldownSeconds = max(0, (int) SystemSetting::get('facility_rescan_cooldown_seconds', self::DEFAULT_RESCAN_COOLDOWN_SECONDS));
            $recentAuth = AccessAuthorization::with('facilityUsage')
                ->where('member_id', $lockedMember->id)
                ->where('facility_id', $lockedFacility->id)
                ->where(function ($q) use ($now, $cooldownSeconds) {
                    $q->where(function ($open) use ($now) {
                        $open->where('outcome', AccessAuthorization::OUTCOME_ISSUED)
                            ->where('expires_at', '>', $now);
                    })->orWhere(function ($recentGranted) use ($now, $cooldownSeconds) {
                        if ($cooldownSeconds > 0) {
                            $recentGranted->where('outcome', AccessAuthorization::OUTCOME_GRANTED)
                                ->where('consumed_at', '>=', $now->copy()->subSeconds($cooldownSeconds));
                        }
                    });
                })
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($recentAuth && $recentAuth->facilityUsage) {
                return $this->formatAuthorizationResult($recentAuth, $recentAuth->facilityUsage, deduplicated: true);
            }

            // Evaluate booking, billing_mode, subscriptions, and pricing
            $matchedBooking = null;
            if ($courtBooking !== null) {
                $matchedBooking = CourtBooking::with('bill')->whereKey($courtBooking->id)->lockForUpdate()->firstOrFail();
                $this->validateCourtBookingForCheckIn($matchedBooking, $lockedFacility, $lockedMember, $now);
            } else {
                $matchedBooking = $this->findCheckInCourtBooking($lockedFacility, $lockedMember, $now);
                if ($matchedBooking) {
                    $matchedBooking = CourtBooking::with('bill')->whereKey($matchedBooking->id)->lockForUpdate()->first();
                    if ($matchedBooking && ($matchedBooking->checked_in_at !== null || ! $matchedBooking->isPaidOrPlanCovered() || $matchedBooking->bill?->status?->value === 'refunded')) {
                        $matchedBooking = null;
                    }
                }
            }

            $chargePaise = 0;
            $settlementSource = null;
            $subscriptionId = null;
            $courtBookingId = null;
            $billId = null;
            $receiptId = null;
            $walletTxId = null;

            if ($matchedBooking && $matchedBooking->isPaidOrPlanCovered()) {
                $settlementSource = 'court_booking_prepaid';
                $courtBookingId = $matchedBooking->id;
                if ($matchedBooking->checked_in_at === null) {
                    $matchedBooking->update(['checked_in_at' => $now]);
                }
            } elseif ($lockedFacility->billing_mode === Facility::BILLING_FREE_WITH_MEMBERSHIP) {
                $settlementSource = 'included_membership';
            } else {
                $entitlement = in_array($lockedFacility->billing_mode, [Facility::BILLING_SUBSCRIPTION_ONLY, Facility::BILLING_HYBRID], true)
                    ? $this->subscriptionService->checkEntitlement($lockedMember, $facilityCode, $now)
                    : ['is_plan_covered' => false];

                if ($entitlement['is_plan_covered'] ?? false) {
                    $settlementSource = 'subscription';
                    $subscriptionId = $entitlement['subscription']?->id;
                } elseif ($lockedFacility->billing_mode === Facility::BILLING_SUBSCRIPTION_ONLY) {
                    $reason = "Facility '{$lockedFacility->name}' requires an active {$facilityCode} subscription.";
                    $this->logDeniedEvent($lockedMember->person_id, null, $lockedFacility, $cardOrPassToken ?: $biometricUserId, $device, $reason);

                    return ['authorized' => false, 'reason' => $reason];
                } else {
                    // Chargeable Pay-Per-Use settlement
                    $pricing = $this->resolveFacilityTariffPricing($lockedFacility, $overrideTariff);
                    $chargePaise = $pricing['net_paise'];

                    if ($chargePaise > 0) {
                        $businessDateStr = app(BusinessDateService::class)->getBusinessDate($now);
                        app(PeriodClosingService::class)->assertDateNotClosed($businessDateStr);

                        if ($tenderType === TenderType::PREPAID) {
                            $wallet = $lockedMember->wallet
                                ? WalletAccount::whereKey($lockedMember->wallet->id)->lockForUpdate()->first()
                                : null;

                            if (! $wallet) {
                                $reason = "No prepaid wallet account exists for member #{$lockedMember->membership_number}.";
                                $this->logDeniedEvent($lockedMember->person_id, null, $lockedFacility, $cardOrPassToken ?: $biometricUserId, $device, $reason);

                                return ['authorized' => false, 'reason' => $reason];
                            }

                            $available = $wallet->getAvailablePaise();
                            if ($available < $chargePaise) {
                                $reason = sprintf(
                                    'Insufficient wallet balance. Available: ₹%.2f, Required: ₹%.2f.',
                                    $available / 100,
                                    $chargePaise / 100
                                );
                                $this->logDeniedEvent($lockedMember->person_id, null, $lockedFacility, $cardOrPassToken ?: $biometricUserId, $device, $reason);

                                return [
                                    'authorized' => false,
                                    'reason' => $reason,
                                    'required_paise' => $chargePaise,
                                    'wallet_balance_paise' => $available,
                                ];
                            }
                        } else {
                            if (! $shift || ! $shift->isOpen()) {
                                throw new ShiftNotOpenException("An open counter shift is required for attended {$tenderType->label()} collections.");
                            }
                        }

                        $itemName = $pricing['tariff']
                            ? "{$pricing['tariff']->name} ({$lockedFacility->name})"
                            : "Facility Usage ({$lockedFacility->name})";

                        $actorId = $staffUser?->id ?? auth()->id() ?? User::orderBy('id')->value('id');
                        $bill = $this->billingService->createDraftBill(
                            shift: $tenderType === TenderType::PREPAID ? null : $shift,
                            customer: $lockedMember,
                            departmentCode: $pricing['department_code'],
                            items: [[
                                'department_code' => $pricing['department_code'],
                                'item_type' => 'facility_usage',
                                'item_id' => $pricing['tariff']?->id,
                                'item_name' => $itemName,
                                'quantity' => 1,
                                'unit_price_paise' => $pricing['gross_paise'],
                                'tax_percent' => $pricing['tax_percent'],
                            ]],
                            idempotencyKey: "bill_{$key}",
                            notes: "Facility access: {$lockedFacility->name} ({$lockedFacility->code})",
                            userId: $actorId,
                        );

                        $checkoutResult = $this->billingService->checkout(
                            bill: $bill,
                            tenders: [[
                                'tender_type' => $tenderType,
                                'amount_paise' => $bill->net_amount_paise,
                                'reference' => "FAC-{$lockedFacility->code}",
                            ]],
                            userId: $actorId,
                        );

                        $receipt = $checkoutResult['receipts'][0] ?? null;
                        $billId = $bill->id;
                        $receiptId = $receipt?->id;
                        $walletTxId = $receipt?->wallet_transaction_id;
                    }

                    $settlementSource = match ($tenderType) {
                        TenderType::CASH => 'cash_attended',
                        TenderType::DIGITAL => 'digital_attended',
                        default => 'wallet_pay_per_use',
                    };
                }
            }

            $usage = FacilityUsage::create([
                'usage_number' => $this->nextUsageNumber(),
                'facility_id' => $lockedFacility->id,
                'facility_code' => $facilityCode,
                'member_id' => $lockedMember->id,
                'subscription_id' => $subscriptionId,
                'court_booking_id' => $courtBookingId,
                'bill_id' => $billId,
                'payment_receipt_id' => $receiptId,
                'wallet_transaction_id' => $walletTxId,
                'billing_mode_snapshot' => (string) $lockedFacility->billing_mode,
                'settlement_source' => $settlementSource,
                'charge_paise' => $chargePaise,
                'status' => 'authorized',
                'idempotency_key' => $key,
                'used_at' => $now,
                'created_by_user_id' => $staffUser?->id ?? auth()->id(),
                'notes' => $courtBookingId ? "Checked in under Court Booking #{$courtBookingId}" : null,
            ]);

            $auth = $this->issueSingleUseAuthorization(
                usage: $usage,
                facility: $lockedFacility,
                facilityCode: $facilityCode,
                personId: $lockedMember->person_id,
                memberId: $lockedMember->id,
                guestPassId: null,
                device: $device,
                cardNumber: $resolved['card']?->card_number ?? $this->normalizeTokenForAudit($cardOrPassToken),
                biometricUserId: $resolved['biometric']?->device_user_id ?? $biometricUserId,
                idempotencyKey: $key,
            );

            return $this->formatAuthorizationResult($auth, $usage);
        });
    }

    /**
     * Confirm single-use AccessAuthorization outcome from gate hardware / bridge / attended check-in.
     * Supports 'granted', 'gate_failed', and 'outcome_unknown'.
     *
     * @return array<string, mixed>
     */
    public function recordAuthorizationOutcome(
        string $authorizationCode,
        string $outcome,
        ?string $failureReason = null,
        ?string $deviceIdentifier = null
    ): array {
        if (! in_array($outcome, [
            AccessAuthorization::OUTCOME_GRANTED,
            AccessAuthorization::OUTCOME_GATE_FAILED,
            AccessAuthorization::OUTCOME_UNKNOWN,
        ], true)) {
            throw new InvalidArgumentException("Invalid gate outcome '{$outcome}'.");
        }

        $result = DB::transaction(function () use ($authorizationCode, $outcome, $failureReason, $deviceIdentifier) {
            /** @var AccessAuthorization $auth */
            $auth = AccessAuthorization::with(['facilityUsage', 'guestPass', 'deviceMapping'])
                ->where('authorization_code', trim($authorizationCode))
                ->lockForUpdate()
                ->firstOrFail();

            if ($auth->outcome === AccessAuthorization::OUTCOME_REVERSED) {
                throw new InvalidArgumentException("Access authorization '{$auth->authorization_code}' was already reversed.");
            }

            if ($auth->outcome === AccessAuthorization::OUTCOME_GRANTED || $auth->consumed_at !== null) {
                throw new InvalidArgumentException("Access authorization '{$auth->authorization_code}' has already been consumed.");
            }

            $now = now();
            $usage = $auth->facilityUsage;
            $deviceId = $deviceIdentifier ?: ($auth->deviceMapping?->device_identifier ?? 'ACCESS-BRIDGE');
            $isExpired = ($auth->expires_at->isPast() && $auth->outcome === AccessAuthorization::OUTCOME_ISSUED)
                || $auth->outcome === AccessAuthorization::OUTCOME_EXPIRED;

            if ($isExpired) {
                if ($outcome === AccessAuthorization::OUTCOME_GRANTED) {
                    // Late physical gate ACK received after TTL expiry (e.g. post-restart recovery):
                    // never silently consume or reverse; flag as outcome_unknown for supervisor confirmation.
                    $note = trim(($failureReason ? $failureReason . ' — ' : '') . 'Late granted outcome received after authorization expiry; requires supervisor confirmation.');
                    $auth->update([
                        'outcome' => AccessAuthorization::OUTCOME_UNKNOWN,
                        'failure_reason' => $note,
                    ]);
                    $usage?->update(['status' => 'gate_outcome_unknown']);

                    $event = AccessEvent::create([
                        'person_id' => $auth->person_id,
                        'guest_pass_id' => $auth->guest_pass_id,
                        'facility_id' => $auth->facility_id,
                        'facility_usage_id' => $usage?->id,
                        'access_authorization_id' => $auth->id,
                        'card_number' => $auth->card_number ?: $auth->biometric_user_id,
                        'facility_code' => $auth->facility_code,
                        'event_type' => 'outcome_unknown',
                        'reason' => $note,
                        'device_id' => $deviceId,
                        'sync_source' => 'online',
                        'recorded_at' => $now,
                    ]);

                    return [
                        'authorization' => $auth->fresh(),
                        'usage' => $usage?->fresh(),
                        'event' => $event,
                        'late_after_expiry' => true,
                    ];
                }

                if ($outcome === AccessAuthorization::OUTCOME_GATE_FAILED) {
                    // Persist expired status cleanly in DB before returning error to caller
                    $auth->update([
                        'outcome' => AccessAuthorization::OUTCOME_EXPIRED,
                        'failure_reason' => $failureReason ?: 'Authorization expired before gate outcome was confirmed.',
                    ]);
                    $usage?->update(['status' => 'expired']);

                    return ['expired_error' => "Access authorization '{$auth->authorization_code}' has expired."];
                }

                // outcome === OUTCOME_UNKNOWN is allowed after timeout because missing-outcome detection occurs after TTL
            }

            if ($outcome === AccessAuthorization::OUTCOME_GRANTED) {
                $auth->update([
                    'outcome' => AccessAuthorization::OUTCOME_GRANTED,
                    'consumed_at' => $now,
                    'failure_reason' => null,
                ]);

                if ($usage) {
                    $usage->update(['status' => 'granted']);
                }

                if ($auth->guest_pass_id) {
                    $pass = GuestPass::whereKey($auth->guest_pass_id)->lockForUpdate()->first();
                    if ($pass) {
                        $pass->increment('entry_count');
                        $pass->refresh();
                        if ($pass->entry_count >= $pass->max_entries) {
                            $pass->update(['status' => PassStatus::USED]);
                        }
                    }
                }

                $event = AccessEvent::create([
                    'person_id' => $auth->person_id,
                    'guest_pass_id' => $auth->guest_pass_id,
                    'facility_id' => $auth->facility_id,
                    'facility_usage_id' => $usage?->id,
                    'access_authorization_id' => $auth->id,
                    'card_number' => $auth->card_number ?: $auth->biometric_user_id,
                    'facility_code' => $auth->facility_code,
                    'event_type' => 'granted',
                    'reason' => $usage?->settlement_source === 'wallet_pay_per_use'
                        ? sprintf('Granted (Wallet debited ₹%.2f)', ($usage->charge_paise / 100))
                        : 'Granted',
                    'device_id' => $deviceId,
                    'sync_source' => 'online',
                    'recorded_at' => $now,
                ]);

                return [
                    'authorization' => $auth->fresh(),
                    'usage' => $usage?->fresh(),
                    'event' => $event,
                ];
            }

            if ($outcome === AccessAuthorization::OUTCOME_GATE_FAILED) {
                $auth->update([
                    'outcome' => AccessAuthorization::OUTCOME_GATE_FAILED,
                    'failure_reason' => $failureReason ?: 'Gate controller rejected or timed out before opening.',
                ]);

                if ($usage) {
                    $usage->update(['status' => 'gate_failed_pending_retry']);
                }

                $event = AccessEvent::create([
                    'person_id' => $auth->person_id,
                    'guest_pass_id' => $auth->guest_pass_id,
                    'facility_id' => $auth->facility_id,
                    'facility_usage_id' => $usage?->id,
                    'access_authorization_id' => $auth->id,
                    'card_number' => $auth->card_number ?: $auth->biometric_user_id,
                    'facility_code' => $auth->facility_code,
                    'event_type' => 'gate_failed',
                    'reason' => $auth->failure_reason,
                    'device_id' => $deviceId,
                    'sync_source' => 'online',
                    'recorded_at' => $now,
                ]);

                return [
                    'authorization' => $auth->fresh(),
                    'usage' => $usage?->fresh(),
                    'event' => $event,
                ];
            }

            // outcome_unknown: handled strictly separately from confirmed gate failure
            $auth->update([
                'outcome' => AccessAuthorization::OUTCOME_UNKNOWN,
                'failure_reason' => $failureReason ?: 'Communication lost after gate unlock command; outcome unconfirmed.',
            ]);

            if ($usage) {
                $usage->update(['status' => 'gate_outcome_unknown']);
            }

            $event = AccessEvent::create([
                'person_id' => $auth->person_id,
                'guest_pass_id' => $auth->guest_pass_id,
                'facility_id' => $auth->facility_id,
                'facility_usage_id' => $usage?->id,
                'access_authorization_id' => $auth->id,
                'card_number' => $auth->card_number ?: $auth->biometric_user_id,
                'facility_code' => $auth->facility_code,
                'event_type' => 'outcome_unknown',
                'reason' => $auth->failure_reason,
                'device_id' => $deviceId,
                'sync_source' => 'online',
                'recorded_at' => $now,
            ]);

            return [
                'authorization' => $auth->fresh(),
                'usage' => $usage?->fresh(),
                'event' => $event,
            ];
        });

        if (isset($result['expired_error'])) {
            throw new InvalidArgumentException($result['expired_error']);
        }

        return $result;
    }

    /**
     * Sweep timed-out 'issued' authorizations past their TTL into persisted 'expired' state
     * so staff see stale unresolved charges and automatic gate reuse is blocked.
     */
    public function expireStaleAuthorizations(?Carbon $asOf = null): int
    {
        $cutoff = $asOf ? $asOf->copy() : now();

        return DB::transaction(function () use ($cutoff): int {
            $stale = AccessAuthorization::with('facilityUsage')
                ->where('outcome', AccessAuthorization::OUTCOME_ISSUED)
                ->where('expires_at', '<=', $cutoff)
                ->lockForUpdate()
                ->get();

            foreach ($stale as $auth) {
                $auth->update([
                    'outcome' => AccessAuthorization::OUTCOME_EXPIRED,
                    'failure_reason' => $auth->failure_reason ?: 'Authorization TTL expired without a gate outcome.',
                ]);
                if ($auth->facilityUsage && $auth->facilityUsage->status === 'authorized') {
                    $auth->facilityUsage->update(['status' => 'expired']);
                }
            }

            return $stale->count();
        });
    }

    /**
     * Re-issue unlock eligibility for a confirmed 'gate_failed' (or supervisor-approved 'expired') authorization using the same paid usage (no second debit).
     */
    public function retryFailedAuthorization(AccessAuthorization $authorization, bool $allowExpired = false): AccessAuthorization
    {
        return DB::transaction(function () use ($authorization, $allowExpired) {
            /** @var AccessAuthorization $locked */
            $locked = AccessAuthorization::with('facilityUsage')->whereKey($authorization->id)->lockForUpdate()->firstOrFail();

            if ($locked->outcome === AccessAuthorization::OUTCOME_REVERSED) {
                throw new InvalidArgumentException("Access authorization '{$locked->authorization_code}' was already reversed and cannot be retried.");
            }

            $allowedOutcomes = $allowExpired
                ? [AccessAuthorization::OUTCOME_GATE_FAILED, AccessAuthorization::OUTCOME_EXPIRED]
                : [AccessAuthorization::OUTCOME_GATE_FAILED];

            if (! in_array($locked->outcome, $allowedOutcomes, true)) {
                throw new InvalidArgumentException("Only confirmed gate-failed authorizations can be retried without supervision.");
            }

            $locked->update([
                'outcome' => AccessAuthorization::OUTCOME_ISSUED,
                'retry_count' => $locked->retry_count + 1,
                'expires_at' => now()->addSeconds(self::DEFAULT_AUTH_TTL_SECONDS),
                'failure_reason' => null,
            ]);

            $locked->facilityUsage?->update(['status' => 'authorized']);

            return $locked->fresh();
        });
    }

    /**
     * Reverse/refund a paid facility usage following a confirmed gate failure (requires refunds.approve).
     */
    public function reverseFailedAuthorization(
        AccessAuthorization $authorization,
        User $approver,
        string $reason
    ): AccessAuthorization {
        if (! $approver->hasClubPermission('refunds.approve')) {
            throw new UnauthorizedActionException('Only a Manager or Administrator with refund approval permission can reverse a paid gate failure.');
        }

        return DB::transaction(function () use ($authorization, $approver, $reason) {
            /** @var AccessAuthorization $locked */
            $locked = AccessAuthorization::with('facilityUsage.bill')->whereKey($authorization->id)->lockForUpdate()->firstOrFail();

            if ($locked->outcome === AccessAuthorization::OUTCOME_UNKNOWN) {
                throw new InvalidArgumentException('Unknown gate outcomes must be explicitly verified before reversal.');
            }

            if (! in_array($locked->outcome, [AccessAuthorization::OUTCOME_GATE_FAILED, AccessAuthorization::OUTCOME_ISSUED, AccessAuthorization::OUTCOME_EXPIRED], true)) {
                throw new InvalidArgumentException("Authorization in outcome '{$locked->outcome}' cannot be reversed.");
            }

            return $this->performLinkedReversal($locked, $approver, $reason);
        });
    }

    /**
     * Resolve an 'outcome_unknown' authorization after supervisor verification.
     */
    public function resolveUnknownOutcome(
        AccessAuthorization $authorization,
        string $resolution,
        User $supervisor,
        string $reason
    ): AccessAuthorization {
        if (! $supervisor->hasClubPermission('refunds.approve')) {
            throw new UnauthorizedActionException('Only a Manager or Administrator can resolve an unknown gate outcome.');
        }

        return DB::transaction(function () use ($authorization, $resolution, $supervisor, $reason) {
            /** @var AccessAuthorization $locked */
            $locked = AccessAuthorization::with('facilityUsage.bill')->whereKey($authorization->id)->lockForUpdate()->firstOrFail();

            $isMissingOutcome = $locked->outcome === AccessAuthorization::OUTCOME_ISSUED && $locked->expires_at->isPast();
            if (! in_array($locked->outcome, [AccessAuthorization::OUTCOME_UNKNOWN, AccessAuthorization::OUTCOME_EXPIRED], true) && ! $isMissingOutcome) {
                throw new InvalidArgumentException('Only authorizations with unknown, expired, or missing gate outcomes can be resolved here.');
            }

            if ($resolution === 'confirm_entered') {
                $now = now();
                $locked->update([
                    'outcome' => AccessAuthorization::OUTCOME_GRANTED,
                    'consumed_at' => $now,
                    'failure_reason' => "Verified entered by {$supervisor->name}: {$reason}",
                ]);
                $locked->facilityUsage?->update(['status' => 'granted']);

                if ($locked->guest_pass_id) {
                    $pass = GuestPass::whereKey($locked->guest_pass_id)->lockForUpdate()->first();
                    if ($pass) {
                        $pass->increment('entry_count');
                        $pass->refresh();
                        if ($pass->entry_count >= $pass->max_entries) {
                            $pass->update(['status' => PassStatus::USED]);
                        }
                    }
                }

                AccessEvent::create([
                    'person_id' => $locked->person_id,
                    'guest_pass_id' => $locked->guest_pass_id,
                    'facility_id' => $locked->facility_id,
                    'facility_usage_id' => $locked->facilityUsage?->id,
                    'access_authorization_id' => $locked->id,
                    'card_number' => $locked->card_number ?: $locked->biometric_user_id,
                    'facility_code' => $locked->facility_code,
                    'event_type' => 'granted',
                    'reason' => "Supervisor confirmed entry ({$supervisor->name}): {$reason}",
                    'device_id' => $locked->deviceMapping?->device_identifier ?? 'SUPERVISOR-VERIFY',
                    'sync_source' => 'online',
                    'recorded_at' => $now,
                ]);

                return $locked->fresh();
            }

            if ($resolution === 'confirm_failed_reverse') {
                return $this->performLinkedReversal($locked, $supervisor, $reason);
            }

            throw new InvalidArgumentException("Invalid unknown-outcome resolution '{$resolution}'.");
        });
    }

    private function performLinkedReversal(AccessAuthorization $locked, User $approver, string $reason): AccessAuthorization
    {
        $usage = $locked->facilityUsage;
        $refundId = null;

        if ($usage && $usage->bill && (int) $usage->charge_paise > 0) {
            $refund = $this->billingService->refund(
                bill: $usage->bill,
                amountPaise: (int) $usage->charge_paise,
                reason: "Gate failure reversal ({$locked->authorization_code}): {$reason}",
                approver: $approver,
                idempotencyKey: "auth_rev_{$locked->id}",
                returnStock: false,
                refundToWallet: $usage->settlement_source === 'wallet_pay_per_use' ? true : null,
            );
            $refundId = $refund->id;
        }

        $locked->update([
            'outcome' => AccessAuthorization::OUTCOME_REVERSED,
            'failure_reason' => "Reversed by {$approver->name}: {$reason}",
        ]);

        if ($usage) {
            $usage->update([
                'status' => 'reversed',
                'refund_id' => $refundId,
                'notes' => trim(($usage->notes ? $usage->notes . "\n" : '') . "Reversed: {$reason}"),
            ]);
        }

        AccessEvent::create([
            'person_id' => $locked->person_id,
            'guest_pass_id' => $locked->guest_pass_id,
            'facility_id' => $locked->facility_id,
            'facility_usage_id' => $usage?->id,
            'access_authorization_id' => $locked->id,
            'card_number' => $locked->card_number ?: $locked->biometric_user_id,
            'facility_code' => $locked->facility_code,
            'event_type' => 'reversed',
            'reason' => "Authorized reversal by {$approver->name}: {$reason}",
            'device_id' => $locked->deviceMapping?->device_identifier ?? 'ADMIN-REVERSAL',
            'sync_source' => 'online',
            'recorded_at' => now(),
        ]);

        return $locked->fresh();
    }

    private function validateCourtBookingForCheckIn(CourtBooking $booking, Facility $facility, Member $member, Carbon $now): void
    {
        if ((int) $booking->facility_id !== (int) $facility->id) {
            throw new InvalidArgumentException("Court booking {$booking->booking_number} belongs to another facility and cannot check into {$facility->name}.");
        }

        if ((int) $booking->member_id !== (int) $member->id) {
            throw new InvalidArgumentException("Court booking {$booking->booking_number} belongs to another member.");
        }

        if ($booking->refund_id !== null || $booking->cancelled_at !== null || $booking->status !== 'confirmed' || $booking->bill?->status?->value === 'refunded') {
            throw new InvalidArgumentException("Court booking {$booking->booking_number} is cancelled, refunded, or not in confirmed status ({$booking->status}).");
        }

        if ($booking->checked_in_at !== null) {
            throw new InvalidArgumentException("Court booking {$booking->booking_number} has already been checked in (single-use check-in).");
        }

        if (! $booking->isPaidOrPlanCovered()) {
            throw new PaymentRequiredException("Court booking {$booking->booking_number} has no confirmed payment or subscription coverage.");
        }

        $leadWindowMinutes = max(0, (int) SystemSetting::get('court_checkin_lead_minutes', 15));
        $bookingDate = $booking->booking_date->toDateString();
        $slotStart = Carbon::parse("{$bookingDate} {$booking->start_time}");
        $slotEnd = Carbon::parse("{$bookingDate} {$booking->end_time}");

        if ($now->lt($slotStart->copy()->subMinutes($leadWindowMinutes)) || $now->gte($slotEnd)) {
            throw new InvalidArgumentException(sprintf(
                'Court booking %s is outside its allowed check-in window (%s to %s).',
                $booking->booking_number,
                $slotStart->copy()->subMinutes($leadWindowMinutes)->format('d M H:i'),
                $slotEnd->format('d M H:i')
            ));
        }
    }

    private function findCheckInCourtBooking(Facility $facility, Member $member, Carbon $now): ?CourtBooking
    {
        if ($facility->type !== 'court') {
            return null;
        }

        $todayStr = $now->toDateString();
        $leadWindowMinutes = max(0, (int) SystemSetting::get('court_checkin_lead_minutes', 15));
        $windowStart = $now->copy()->addMinutes($leadWindowMinutes)->format('H:i:s');
        $windowEnd = $now->copy()->format('H:i:s');

        return CourtBooking::with('bill')
            ->where('facility_id', $facility->id)
            ->where('member_id', $member->id)
            ->where('booking_date', $todayStr)
            ->where('status', 'confirmed')
            ->whereNull('checked_in_at')
            ->whereNull('refund_id')
            ->whereNull('cancelled_at')
            ->where('start_time', '<=', $windowStart)
            ->where('end_time', '>', $windowEnd)
            ->orderBy('start_time')
            ->first()
            ?->tap(function () {}) // keep fluent
            ?: null;
    }

    private function issueSingleUseAuthorization(
        FacilityUsage $usage,
        Facility $facility,
        string $facilityCode,
        ?int $personId,
        ?int $memberId,
        ?int $guestPassId,
        ?DeviceMapping $device,
        ?string $cardNumber,
        ?string $biometricUserId,
        string $idempotencyKey
    ): AccessAuthorization {
        return AccessAuthorization::create([
            'authorization_code' => 'AUTH-' . date('YmdHis') . '-' . strtoupper(Str::random(8)),
            'facility_usage_id' => $usage->id,
            'facility_id' => $facility->id,
            'facility_code' => $facilityCode,
            'person_id' => $personId,
            'member_id' => $memberId,
            'guest_pass_id' => $guestPassId,
            'device_mapping_id' => $device?->id,
            'card_number' => $this->normalizeTokenForAudit($cardNumber),
            'biometric_user_id' => $biometricUserId,
            'outcome' => AccessAuthorization::OUTCOME_ISSUED,
            'expires_at' => now()->addSeconds(self::DEFAULT_AUTH_TTL_SECONDS),
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatAuthorizationResult(
        AccessAuthorization $auth,
        FacilityUsage $usage,
        bool $deduplicated = false
    ): array {
        $member = $usage->member_id ? $usage->member()->with(['person', 'wallet'])->first() : null;

        return [
            'authorized' => true,
            'deduplicated' => $deduplicated,
            'authorization_code' => $auth->authorization_code,
            'authorization_id' => $auth->id,
            'expires_at' => $auth->expires_at->toIso8601String(),
            'usage_id' => $usage->id,
            'usage_number' => $usage->usage_number,
            'facility_id' => $usage->facility_id,
            'facility_code' => $usage->facility_code,
            'settlement_source' => $usage->settlement_source,
            'charge_paise' => (int) $usage->charge_paise,
            'bill_id' => $usage->bill_id,
            'receipt_id' => $usage->payment_receipt_id,
            'wallet_transaction_id' => $usage->wallet_transaction_id,
            'remaining_wallet_paise' => $member?->wallet ? (int) $member->wallet->getAvailablePaise() : null,
            'holder_name' => $member?->name ?? ($usage->guest?->name ?? 'Guest'),
            'reason' => $deduplicated
                ? 'Active authorization reused (duplicate scan prevented).'
                : ($usage->charge_paise > 0
                    ? sprintf('Charged ₹%.2f (%s).', $usage->charge_paise / 100, $usage->settlement_source)
                    : "Authorized ({$usage->settlement_source})."),
        ];
    }

    private function logDeniedEvent(
        ?int $personId,
        ?GuestPass $pass,
        Facility $facility,
        ?string $token,
        ?DeviceMapping $device,
        string $reason
    ): void {
        AccessEvent::create([
            'person_id' => $personId,
            'guest_pass_id' => $pass?->id,
            'facility_id' => $facility->id,
            'card_number' => $this->normalizeTokenForAudit($token),
            'facility_code' => $this->normalizeFacilityCode($facility),
            'event_type' => 'denied',
            'reason' => $reason,
            'device_id' => $device?->device_identifier ?? 'FACILITY-DESK',
            'sync_source' => 'online',
            'recorded_at' => now(),
        ]);
    }

    private function normalizeTokenForAudit(?string $rawToken): ?string
    {
        $trimmed = trim((string) $rawToken);
        if ($trimmed === '') {
            return null;
        }

        $qrToken = app(MemberGateTokenService::class)->extractToken($trimmed);

        return Str::limit($qrToken ?? $trimmed, 64, '');
    }

    private function nextUsageNumber(): string
    {
        return 'USG-' . date('YmdHis') . '-' . strtoupper(Str::random(5));
    }
}
