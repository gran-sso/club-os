<?php

namespace App\Domain\Access\Services;

use App\Domain\Access\Models\AccessAuthorization;
use App\Domain\Access\Models\AccessBridge;
use App\Domain\Access\Models\AccessEvent;
use App\Domain\Access\Models\BiometricEnrollment;
use App\Domain\Access\Models\DeviceMapping;
use App\Domain\Access\Models\GuestPass;
use App\Domain\Facility\Models\FacilitySubscription;
use App\Domain\Facility\Services\FacilityUsageService;
use App\Domain\Integrations\Adapters\SimulatorAccessBridgeAdapter;
use App\Domain\Integrations\Adapters\VendorHttpLanBridgeAdapter;
use App\Domain\Integrations\Contracts\AccessBridgeAdapterInterface;
use App\Domain\Membership\Models\Card;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\CardStatus;
use App\Domain\Shared\Enums\MemberStatus;
use App\Domain\Shared\Enums\PassStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Facility;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AccessBridgeService
{
    public function __construct(
        protected FacilityUsageService $facilityUsageService
    ) {}

    public function resolveAdapter(AccessBridge $bridge): AccessBridgeAdapterInterface
    {
        return match ($bridge->adapter_driver) {
            'http_lan_bridge' => app(VendorHttpLanBridgeAdapter::class),
            default => app(SimulatorAccessBridgeAdapter::class),
        };
    }

    /**
     * Provision a new authenticated LAN Access Bridge and return the model + one-time plaintext token.
     *
     * @param  array<int>  $allowedFacilityIds
     * @return array{bridge: AccessBridge, plain_token: string}
     */
    public function createBridge(
        string $bridgeCode,
        string $name,
        array $allowedFacilityIds,
        string $adapterDriver = 'simulator',
        ?int $offlineMaxDurationMinutes = null,
        ?string $notes = null
    ): array {
        $plainToken = 'ab_' . Str::random(40);
        $maxOffline = $offlineMaxDurationMinutes
            ?? max(5, (int) SystemSetting::get('access_bridge_max_offline_minutes', 240));

        $bridge = AccessBridge::create([
            'bridge_code' => strtoupper(trim($bridgeCode)),
            'name' => trim($name),
            'adapter_driver' => $adapterDriver,
            'token_hash' => hash('sha256', $plainToken),
            'allowed_facility_ids' => array_values(array_unique(array_map('intval', $allowedFacilityIds))),
            'offline_max_duration_minutes' => $maxOffline,
            'is_active' => true,
            'notes' => $notes,
        ]);

        return [
            'bridge' => $bridge,
            'plain_token' => $plainToken,
        ];
    }

    public function rotateToken(AccessBridge $bridge): string
    {
        $plainToken = 'ab_' . Str::random(40);
        $bridge->update(['token_hash' => hash('sha256', $plainToken)]);

        return $plainToken;
    }

    public function authenticateBridge(?string $plainToken): AccessBridge
    {
        $raw = trim((string) $plainToken);
        if ($raw === '') {
            throw new UnauthorizedActionException('Missing Access Bridge bearer token.');
        }

        $candidateHash = hash('sha256', $raw);
        $bridges = AccessBridge::where('is_active', true)->get();

        foreach ($bridges as $bridge) {
            if (hash_equals($bridge->token_hash, $candidateHash)) {
                $bridge->update(['last_seen_at' => now()]);

                return $bridge;
            }
        }

        throw new UnauthorizedActionException('Invalid or inactive Access Bridge token.');
    }

    public function authorizeDeviceForBridge(AccessBridge $bridge, string $deviceIdentifier): DeviceMapping
    {
        $device = DeviceMapping::with('facility')
            ->where('device_identifier', trim($deviceIdentifier))
            ->first();

        if (! $device || ! $device->is_active) {
            throw new UnauthorizedActionException("Device '{$deviceIdentifier}' is not registered or is inactive.");
        }

        if ((int) $device->access_bridge_id !== (int) $bridge->id) {
            throw new UnauthorizedActionException("Device '{$deviceIdentifier}' is not assigned to bridge {$bridge->bridge_code}.");
        }

        if (! $device->facility_id || ! $bridge->allowsFacilityId((int) $device->facility_id)) {
            throw new UnauthorizedActionException("Bridge {$bridge->bridge_code} is not authorized for facility assigned to '{$deviceIdentifier}'.");
        }

        $device->update(['last_heartbeat_at' => now()]);

        return $device;
    }

    /**
     * Authorize an online reader/biometric controller scan restricted strictly to the bridge's devices/facilities.
     *
     * @return array<string, mixed>
     */
    public function authorizeOnlineEntry(
        AccessBridge $bridge,
        string $deviceIdentifier,
        ?string $cardOrPassToken = null,
        ?string $biometricUserId = null,
        ?string $idempotencyKey = null
    ): array {
        $device = $this->authorizeDeviceForBridge($bridge, $deviceIdentifier);

        return $this->facilityUsageService->checkAndAuthorizeEntry(
            facilityIdentifier: $device->facility_id,
            cardOrPassToken: $cardOrPassToken,
            biometricUserId: $biometricUserId,
            device: $device,
            idempotencyKey: $idempotencyKey,
            isAttended: false,
            attendedTenderType: TenderType::PREPAID,
        );
    }

    /**
     * Confirm single-use authorization outcome reported by the local bridge.
     *
     * @return array<string, mixed>
     */
    public function recordOutcomeFromBridge(
        AccessBridge $bridge,
        string $deviceIdentifier,
        string $authorizationCode,
        string $outcome,
        ?string $failureReason = null
    ): array {
        $device = $this->authorizeDeviceForBridge($bridge, $deviceIdentifier);

        $auth = AccessAuthorization::where('authorization_code', trim($authorizationCode))->firstOrFail();
        if ((int) $auth->facility_id !== (int) $device->facility_id) {
            throw new UnauthorizedActionException("Authorization {$authorizationCode} does not belong to device '{$deviceIdentifier}' facility.");
        }

        if ($auth->device_mapping_id !== null && (int) $auth->device_mapping_id !== (int) $device->id) {
            throw new UnauthorizedActionException("Authorization {$authorizationCode} was issued for another gate device.");
        }

        return $this->facilityUsageService->recordAuthorizationOutcome(
            authorizationCode: $authorizationCode,
            outcome: $outcome,
            failureReason: $failureReason,
            deviceIdentifier: $device->device_identifier,
        );
    }

    public function resolveEffectiveOfflineMaxMinutes(AccessBridge $bridge): int
    {
        $globalMax = max(1, (int) SystemSetting::get('access_bridge_max_offline_minutes', 240));
        $bridgeMax = (int) ($bridge->offline_max_duration_minutes ?? 0);

        return $bridgeMax > 0 ? min($bridgeMax, $globalMax) : $globalMax;
    }

    /**
     * Build compact offline entitlement snapshot strictly for this bridge's allowed facilities.
     * Never exports cached wallet balances or raw biometric templates, denies limited-entry guest passes
     * offline where durable cross-device/restart enforcement cannot be guaranteed, and anchors cache expiry
     * strictly to the server sync timestamp capped by access_bridge_max_offline_minutes.
     *
     * @return array<string, mixed>
     */
    public function buildOfflineSnapshot(AccessBridge $bridge): array
    {
        $now = now();
        $globalMaxMinutes = max(1, (int) SystemSetting::get('access_bridge_max_offline_minutes', 240));
        $maxOfflineMinutes = $this->resolveEffectiveOfflineMaxMinutes($bridge);
        $allowedFacilityIds = array_values(array_unique(array_map('intval', $bridge->allowed_facility_ids ?? [])));

        $facilities = Facility::whereIn('id', $allowedFacilityIds)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $devices = DeviceMapping::where('access_bridge_id', $bridge->id)
            ->whereIn('facility_id', $allowedFacilityIds)
            ->where('is_active', true)
            ->get();

        $facilityRecords = $facilities->map(function (Facility $f): array {
            // Runnable local bridge with durable offline counter persistence is pending;
            // limited-entry passes cannot yet be durably enforced across disconnected devices/restarts.
            return [
                'id' => $f->id,
                'code' => $f->code,
                'name' => $f->name,
                'facility_code' => $this->facilityUsageService->normalizeFacilityCode($f),
                'billing_mode' => $f->billing_mode,
                'offline_single_use_pass_supported' => false,
            ];
        })->values()->all();

        $allowedFacilityCodes = collect($facilityRecords)->pluck('facility_code')->unique()->values()->all();

        $activeMembers = Member::with([
            'cards' => fn ($q) => $q->where('status', CardStatus::ACTIVE),
            'person.biometricEnrollments' => fn ($q) => $q->where('is_active', true),
        ])
            ->where('status', MemberStatus::ACTIVE)
            ->where(function ($q) use ($now) {
                $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now->toDateString());
            })
            ->get();

        $memberEntitlements = $activeMembers->map(function (Member $m): array {
            $bioIds = $m->person
                ? $m->person->biometricEnrollments->pluck('device_user_id')->values()->all()
                : [];

            return [
                'member_id' => $m->id,
                'membership_number' => $m->membership_number,
                'valid_until' => $m->valid_until?->toDateString(),
                'card_numbers' => $m->cards->pluck('card_number')->values()->all(),
                'biometric_user_ids' => $bioIds,
            ];
        })->values()->all();

        $subscriptions = FacilitySubscription::whereIn('facility_code', $allowedFacilityCodes)
            ->where('status', 'active')
            ->where('starts_at', '<=', $now->toDateString())
            ->where('ends_at', '>', $now->toDateString())
            ->get(['id', 'member_id', 'facility_code', 'starts_at', 'ends_at'])
            ->map(fn (FacilitySubscription $s) => [
                'subscription_id' => $s->id,
                'member_id' => $s->member_id,
                'facility_code' => $s->facility_code,
                'starts_at' => $s->starts_at->toDateString(),
                'ends_at' => $s->ends_at->toDateString(),
            ])
            ->values()
            ->all();

        $passes = GuestPass::where('status', PassStatus::ACTIVE)
            ->where('valid_until', '>=', $now)
            ->where(function ($q) use ($allowedFacilityCodes) {
                $q->whereIn('facility_code', $allowedFacilityCodes)
                    ->orWhere('facility_code', 'all');
                if (in_array('card_room', $allowedFacilityCodes, true)) {
                    $q->orWhere('facility_code', 'bar_card_room');
                }
            })
            ->get()
            ->map(function (GuestPass $p): array {
                // Any finite limited-entry pass (single-use or N-entry) must be denied offline when
                // durable cross-device and restart-safe consumption cannot be guaranteed locally.
                $maxEntries = (int) $p->max_entries;
                $offlineAllowed = $maxEntries === 0;
                $denyReason = $maxEntries <= 1
                    ? 'single_use_pass_denied_offline'
                    : 'limited_entry_pass_denied_offline';

                return [
                    'guest_pass_id' => $p->id,
                    'pass_code' => $p->pass_code,
                    'facility_code' => $p->facility_code,
                    'valid_from' => $p->valid_from->toIso8601String(),
                    'valid_until' => $p->valid_until->toIso8601String(),
                    'entry_count' => (int) $p->entry_count,
                    'max_entries' => $maxEntries,
                    'offline_allowed' => $offlineAllowed,
                    'offline_deny_reason' => $offlineAllowed ? null : $denyReason,
                ];
            })
            ->values()
            ->all();

        $bridge->update(['last_snapshot_at' => $now]);

        return [
            'bridge_code' => $bridge->bridge_code,
            'snapshot_generated_at' => $now->toIso8601String(),
            'last_server_sync_at' => $now->toIso8601String(),
            'offline_max_duration_minutes' => $maxOfflineMinutes,
            'access_bridge_max_offline_minutes' => $globalMaxMinutes,
            'offline_expires_at' => $now->copy()->addMinutes($maxOfflineMinutes)->toIso8601String(),
            'suspension_revocation_notice' => 'Member suspensions, blocked cards, and revoked passes recorded online while disconnected only take effect on local devices after reconnection and re-sync.',
            'devices' => $devices->map(fn (DeviceMapping $d) => [
                'device_identifier' => $d->device_identifier,
                'facility_id' => $d->facility_id,
                'facility_code' => $d->facility_code,
                'auth_method' => $d->auth_method,
            ])->values()->all(),
            'facilities' => $facilityRecords,
            'members' => $memberEntitlements,
            'subscriptions' => $subscriptions,
            'guest_passes' => $passes,
        ];
    }

    /**
     * Deterministic offline gate evaluation executed by local LAN bridge using its cached snapshot.
     * Enforces: offline window limit, entitlement expiry, single-use pass denial, and NO offline prepaid wallet debits.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{authorized: bool, settlement_source?: string, reason: string, member_id?: int, guest_pass_id?: int}
     */
    public function evaluateOfflineAccess(
        array $snapshot,
        string $deviceIdentifier,
        ?string $cardOrPassToken = null,
        ?string $biometricUserId = null,
        ?Carbon $at = null
    ): array {
        $now = $at ? $at->copy() : now();

        // 1. Enforce maximum offline outage duration strictly anchored to last successful server sync
        if (empty($snapshot['snapshot_generated_at'])) {
            return [
                'authorized' => false,
                'reason' => 'offline_window_expired: Missing server sync anchor timestamp.',
            ];
        }

        $syncedAt = Carbon::parse((string) $snapshot['snapshot_generated_at']);
        $globalCapMinutes = max(1, (int) SystemSetting::get('access_bridge_max_offline_minutes', 240));
        $snapshotCapMinutes = max(1, (int) ($snapshot['offline_max_duration_minutes'] ?? $globalCapMinutes));
        $effectiveMaxMinutes = min($snapshotCapMinutes, $globalCapMinutes);
        $offlineExpiresAt = $syncedAt->copy()->addMinutes($effectiveMaxMinutes);

        if (! empty($snapshot['offline_expires_at'])) {
            $declaredExpiresAt = Carbon::parse((string) $snapshot['offline_expires_at']);
            if ($declaredExpiresAt->lt($offlineExpiresAt)) {
                $offlineExpiresAt = $declaredExpiresAt;
            }
        }

        if ($now->gt($offlineExpiresAt)) {
            return [
                'authorized' => false,
                'reason' => 'offline_window_expired: Local cache exceeded maximum permitted offline duration.',
            ];
        }

        // 2. Locate device & facility inside this bridge's snapshot
        $device = collect($snapshot['devices'] ?? [])->firstWhere('device_identifier', trim($deviceIdentifier));
        if (! $device) {
            return ['authorized' => false, 'reason' => "Device '{$deviceIdentifier}' not permitted on offline snapshot."];
        }

        $facility = collect($snapshot['facilities'] ?? [])->firstWhere('id', $device['facility_id']);
        if (! $facility) {
            return ['authorized' => false, 'reason' => 'Facility not configured on offline snapshot.'];
        }

        $facilityCode = (string) $facility['facility_code'];
        $billingMode = (string) $facility['billing_mode'];

        // 3. Check Guest Pass first if token matches a cached pass
        if ($cardOrPassToken !== null && trim($cardOrPassToken) !== '') {
            $token = trim($cardOrPassToken);
            $pass = collect($snapshot['guest_passes'] ?? [])->firstWhere('pass_code', $token);
            if ($pass) {
                $matchesFac = $pass['facility_code'] === 'all'
                    || $pass['facility_code'] === $facilityCode
                    || ($facilityCode === 'card_room' && $pass['facility_code'] === 'bar_card_room');

                if (! $matchesFac) {
                    return ['authorized' => false, 'reason' => 'Guest pass is not valid for this facility.'];
                }

                if (! ($pass['offline_allowed'] ?? false) || (int) ($pass['max_entries'] ?? 1) >= 1) {
                    $isSingle = (int) ($pass['max_entries'] ?? 1) <= 1;

                    return [
                        'authorized' => false,
                        'reason' => $isSingle
                            ? 'Single-use guest pass denied while offline because cross-device usage cannot be enforced.'
                            : 'Limited-entry guest pass denied while offline because cross-device remaining entries cannot be durably enforced.',
                    ];
                }

                $validFrom = Carbon::parse((string) $pass['valid_from']);
                $validUntil = Carbon::parse((string) $pass['valid_until']);
                if ($now->lt($validFrom) || $now->gt($validUntil)) {
                    return ['authorized' => false, 'reason' => 'Guest pass has expired.'];
                }

                return [
                    'authorized' => true,
                    'settlement_source' => 'guest_pass_offline',
                    'guest_pass_id' => (int) $pass['guest_pass_id'],
                    'reason' => 'Offline access granted via cached multi-entry guest pass.',
                ];
            }
        }

        // 4. Match Member by card UID or biometric device_user_id
        $member = null;
        if ($biometricUserId !== null && trim($biometricUserId) !== '') {
            $bioId = trim($biometricUserId);
            $member = collect($snapshot['members'] ?? [])->first(
                fn ($m) => in_array($bioId, $m['biometric_user_ids'] ?? [], true)
            );
        } elseif ($cardOrPassToken !== null && trim($cardOrPassToken) !== '') {
            $token = trim($cardOrPassToken);
            $member = collect($snapshot['members'] ?? [])->first(
                fn ($m) => in_array($token, $m['card_numbers'] ?? [], true)
            );
        }

        if (! $member) {
            return ['authorized' => false, 'reason' => 'Member credential not found in active offline cache.'];
        }

        // Enforce base membership expiry locally during outage
        if (! empty($member['valid_until'])) {
            $memberExpiry = Carbon::parse((string) $member['valid_until'])->endOfDay();
            if ($now->gt($memberExpiry)) {
                return ['authorized' => false, 'reason' => 'Base club membership expired while offline.'];
            }
        }

        // 5. Evaluate billing mode strictly (NEVER charge/debit wallet offline)
        if ($billingMode === Facility::BILLING_FREE_WITH_MEMBERSHIP) {
            return [
                'authorized' => true,
                'settlement_source' => 'included_membership_offline',
                'member_id' => (int) $member['member_id'],
                'reason' => 'Offline entry granted via included club membership entitlement.',
            ];
        }

        if (in_array($billingMode, [Facility::BILLING_SUBSCRIPTION_ONLY, Facility::BILLING_HYBRID], true)) {
            $todayStr = $now->toDateString();
            $activeSub = collect($snapshot['subscriptions'] ?? [])->first(
                fn ($s) => (int) $s['member_id'] === (int) $member['member_id']
                    && $s['facility_code'] === $facilityCode
                    && $s['starts_at'] <= $todayStr
                    && $s['ends_at'] > $todayStr
            );

            if ($activeSub) {
                return [
                    'authorized' => true,
                    'settlement_source' => 'subscription_offline',
                    'member_id' => (int) $member['member_id'],
                    'reason' => 'Offline entry granted via cached paid facility subscription.',
                ];
            }

            if ($billingMode === Facility::BILLING_SUBSCRIPTION_ONLY) {
                return ['authorized' => false, 'reason' => 'No active paid subscription cached for this facility.'];
            }
        }

        return [
            'authorized' => false,
            'reason' => 'Chargeable pay-per-use wallet entry is denied while offline (server ledger required).',
        ];
    }

    /**
     * Ingest offline access events upon internet reconnection without creating duplicates.
     *
     * @param  array<int, array<string, mixed>>  $events
     * @return array{inserted: int, duplicates: int, rejected: int}
     */
    public function syncOfflineEvents(AccessBridge $bridge, array $events): array
    {
        $inserted = 0;
        $duplicates = 0;
        $rejected = 0;

        foreach ($events as $item) {
            $externalId = trim((string) ($item['external_event_id'] ?? ''));
            $deviceIdentifier = trim((string) ($item['device_identifier'] ?? ''));

            if ($externalId === '' || $deviceIdentifier === '') {
                $rejected++;
                continue;
            }

            try {
                $device = $this->authorizeDeviceForBridge($bridge, $deviceIdentifier);
            } catch (UnauthorizedActionException) {
                $rejected++;
                continue;
            }

            $wasCreated = DB::transaction(function () use ($item, $externalId, $device): bool {
                if (AccessEvent::where('external_event_id', $externalId)->exists()) {
                    return false;
                }

                $personId = null;
                if (! empty($item['member_id'])) {
                    $personId = Member::whereKey((int) $item['member_id'])->value('person_id');
                } elseif (! empty($item['biometric_user_id'])) {
                    $personId = BiometricEnrollment::where('device_user_id', (string) $item['biometric_user_id'])
                        ->where('is_active', true)
                        ->value('person_id');
                } elseif (! empty($item['card_number'])) {
                    $card = Card::where('card_number', (string) $item['card_number'])->first();
                    if ($card && $card->cardable instanceof Member) {
                        $personId = $card->cardable->person_id;
                    }
                }

                $eventType = in_array(($item['event_type'] ?? ''), ['granted', 'denied'], true)
                    ? (string) $item['event_type']
                    : 'denied';

                AccessEvent::create([
                    'person_id' => $personId,
                    'guest_pass_id' => ! empty($item['guest_pass_id']) ? (int) $item['guest_pass_id'] : null,
                    'facility_id' => $device->facility_id,
                    'card_number' => $item['card_number'] ?? ($item['biometric_user_id'] ?? null),
                    'facility_code' => $this->facilityUsageService->normalizeFacilityCode($device->facility),
                    'event_type' => $eventType,
                    'reason' => (string) ($item['reason'] ?? 'Offline bridge sync'),
                    'device_id' => $device->device_identifier,
                    'sync_source' => 'offline_bridge',
                    'external_event_id' => $externalId,
                    'recorded_at' => ! empty($item['recorded_at']) ? Carbon::parse((string) $item['recorded_at']) : now(),
                ]);

                return true;
            });

            if ($wasCreated) {
                $inserted++;
            } else {
                $duplicates++;
            }
        }

        return [
            'inserted' => $inserted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
        ];
    }
}
