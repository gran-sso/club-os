<?php

namespace App\Domain\Shared\Services;

use App\Domain\Billing\Models\Bill;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Models\SystemSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class LicenseManager
{
    /**
     * Official Skysys Licensing Hub Ed25519 public key (hex-encoded 32 bytes).
     * Never store any private signing key inside Club OS deployments.
     */
    public const SKYSYS_PUBLIC_KEY_HEX = '5f9be5cc5f0d6714eb5bcc31e1cb7d44c9fd6b831f109ea3089ceb70b304b7f5';

    private const ED25519_SIGNATURE_BYTES = 64;
    private const ED25519_PUBLIC_KEY_BYTES = 32;
    private const ED25519_SECRET_KEY_BYTES = 64;

    /**
     * Complete catalog of commercial product modules for Club OS.
     */
    public const MODULES = [
        'membership' => [
            'id' => 'membership',
            'name' => 'Core Membership & Secretariat',
            'category' => 'Membership & Governance',
            'description' => 'Member directory, membership categories, physical smartcard issuance, family dependents, and statutory governance.',
            'icon' => 'heroicon-o-identification',
            'tier' => 'Core System',
            'is_core' => true,
        ],
        'member_portal' => [
            'id' => 'member_portal',
            'name' => 'Member Self-Service PWA',
            'category' => 'Member Experience',
            'description' => 'Mobile-first PWA for club members: digital membership card, online wallet top-ups, transaction history, and official club notices.',
            'icon' => 'heroicon-o-device-phone-mobile',
            'tier' => 'Digital Member Suite',
            'is_core' => false,
        ],
        'pos_counter' => [
            'id' => 'pos_counter',
            'name' => 'Bar & Counter POS Terminal',
            'category' => 'Hospitality & Commercial',
            'description' => 'High-velocity touch POS counter, running bar tabs, smartcard debiting, table checks, thermal receipts, and cashier drawer reconciliation.',
            'icon' => 'heroicon-o-bolt',
            'tier' => 'F&B Commercial',
            'is_core' => false,
        ],
        'inventory' => [
            'id' => 'inventory',
            'name' => 'Procurement & Inventory Control',
            'category' => 'Operations & Supplies',
            'description' => 'Wholesale inventory items, purchase receipts, supplier balances, stocktaking adjustments, and cost of consumption auditing.',
            'icon' => 'heroicon-o-archive-box',
            'tier' => 'Supply Chain',
            'is_core' => false,
        ],
        'food_contractor' => [
            'id' => 'food_contractor',
            'name' => 'Food Contractor Settlements',
            'category' => 'Hospitality & Commercial',
            'description' => 'Daily kitchen contractor settlement batches, prepaid redemption attribution, and external catering payable reconciliations.',
            'icon' => 'heroicon-o-cake',
            'tier' => 'F&B Commercial',
            'is_core' => false,
        ],
        'lodging' => [
            'id' => 'lodging',
            'name' => 'Guest Rooms & Event Halls',
            'category' => 'Hospitality & Lodging',
            'description' => 'Visual room rack matrix (Rooms 101–105), event/banquet hall bookings, advance deposits, check-in/out workflows, and folio billing.',
            'icon' => 'heroicon-o-home-modern',
            'tier' => 'Club Lodging',
            'is_core' => false,
        ],
        'sports' => [
            'id' => 'sports',
            'name' => 'Sports & Facility Bookings',
            'category' => 'Sports & Recreation',
            'description' => 'Badminton court slot schedule matrix, monthly gym plans, court lights tariff billing, and peak-hour reservation controls.',
            'icon' => 'heroicon-o-trophy',
            'tier' => 'Sports & Wellness',
            'is_core' => false,
        ],
        'hardware_access' => [
            'id' => 'hardware_access',
            'name' => 'Biometric & Turnstile Access',
            'category' => 'Security & Hardware',
            'description' => 'Turnstile controllers, biometric RFID card readers, live access telemetry, and physical security gate bypass logging.',
            'icon' => 'heroicon-o-finger-print',
            'tier' => 'Access Security',
            'is_core' => false,
        ],
        'tally_bridge' => [
            'id' => 'tally_bridge',
            'name' => 'Tally Prime XML Outbox Bridge',
            'category' => 'Accounting & Integrations',
            'description' => 'Automated XML voucher transformation and retryable outbox synchronization for Tally Prime ERP.',
            'icon' => 'heroicon-o-arrow-path',
            'tier' => 'Enterprise Accounting',
            'is_core' => false,
        ],
        'accounting' => [
            'id' => 'accounting',
            'name' => 'Financial Ledger & Departmental P&L',
            'category' => 'Accounting & Finance',
            'description' => 'Double-entry journal vouchers, Chart of Accounts, departmental P&L, balance sheets, and financial audit reports.',
            'icon' => 'heroicon-o-scale',
            'tier' => 'Enterprise Accounting',
            'is_core' => false,
        ],
    ];

    /**
     * Determine if a specific product module is licensed and active for this club.
     */
    public static function isActive(string $module): bool
    {
        // Core membership module is the structural foundation and is always active
        if ($module === 'membership') {
            return true;
        }

        $activeModules = static::getActiveModules();

        return in_array($module, $activeModules, true);
    }

    /**
     * Retrieve array of currently active module keys.
     *
     * @return array<string>
     */
    public static function getActiveModules(): array
    {
        $info = static::getLicenseInfo();

        return $info['modules'] ?? ['membership'];
    }

    /**
     * Retrieve the raw configured license key string (DB -> config/env -> storage file).
     */
    public static function getRawLicenseKey(): ?string
    {
        $rawKey = SystemSetting::get('club_license_key');

        if (empty($rawKey)) {
            $rawKey = config('club.licensing.key');
        }

        if (empty($rawKey)) {
            $licensePath = storage_path('app/license.key');
            if (file_exists($licensePath)) {
                $rawKey = trim((string) file_get_contents($licensePath));
            }
        }

        return ! empty($rawKey) ? trim((string) $rawKey) : null;
    }

    /**
     * Retrieve full license information, checking database, file, and evaluation fallback.
     */
    public static function getLicenseInfo(): array
    {
        $cacheKey = 'club_os_license_info';

        return Cache::remember($cacheKey, 60, function () {
            $rawKey = static::getRawLicenseKey();

            if (! empty($rawKey)) {
                $verified = static::verifyLicenseKey($rawKey);
                $verified['has_sync_token'] = static::hasSyncToken();
                $verified['last_synced_at'] = static::getLastSyncedAt();

                return $verified;
            }

            // Explicit revocation state (blocks evaluation fallback until reactivated or reset)
            $revokedReason = SystemSetting::get('club_license_revoked_reason');
            if (! empty($revokedReason)) {
                return [
                    'valid' => false,
                    'status' => 'revoked',
                    'status_label' => 'License Revoked by Skysys',
                    'revocation_reason' => $revokedReason,
                    'edition' => 'Club OS Starter (Revoked)',
                    'club_name' => config('club.name', 'Malabar Club'),
                    'club_code' => config('club.short_name', 'MC'),
                    'licensee' => 'Revoked Deployment',
                    'issued_at' => null,
                    'expires_at' => null,
                    'days_remaining' => 0,
                    'is_expired' => true,
                    'modules' => ['membership'],
                    'limits' => [
                        'max_members' => 500,
                        'max_pos_terminals' => 1,
                    ],
                    'has_sync_token' => static::hasSyncToken(),
                    'last_synced_at' => static::getLastSyncedAt(),
                    'raw_key' => null,
                ];
            }

            // Default evaluation mode for non-production environments
            if (! app()->environment('production')) {
                return [
                    'valid' => true,
                    'status' => 'evaluation',
                    'status_label' => 'Evaluation Mode (All Modules Unlocked)',
                    'edition' => 'Enterprise Suite (Development Evaluation)',
                    'club_name' => config('club.name', 'Malabar Club'),
                    'club_code' => config('club.short_name', 'MC'),
                    'licensee' => 'Local Development & Quality Assurance',
                    'issued_at' => Carbon::now()->subMonths(1)->toDateString(),
                    'expires_at' => Carbon::now()->addYear()->toDateString(),
                    'days_remaining' => 365,
                    'is_expired' => false,
                    'modules' => array_keys(static::MODULES),
                    'limits' => [
                        'max_members' => 10000,
                        'max_pos_terminals' => 20,
                    ],
                    'has_sync_token' => static::hasSyncToken(),
                    'last_synced_at' => static::getLastSyncedAt(),
                    'raw_key' => null,
                ];
            }

            // Unlicensed production fallback: Core Membership only
            return [
                'valid' => false,
                'status' => 'unlicensed',
                'status_label' => 'Unlicensed (Core Membership Only)',
                'edition' => 'Club OS Starter (Unlicensed)',
                'club_name' => config('club.name', 'Malabar Club'),
                'club_code' => config('club.short_name', 'MC'),
                'licensee' => 'Unlicensed Deployment',
                'issued_at' => null,
                'expires_at' => null,
                'days_remaining' => 0,
                'is_expired' => true,
                'modules' => ['membership'],
                'limits' => [
                    'max_members' => 500,
                    'max_pos_terminals' => 1,
                ],
                'has_sync_token' => static::hasSyncToken(),
                'last_synced_at' => static::getLastSyncedAt(),
                'raw_key' => null,
            ];
        });
    }

    /**
     * Verify a raw license key string using Ed25519 asymmetric public key (with optional legacy HMAC fallback).
     */
    public static function verifyLicenseKey(string $key, ?string $secret = null, ?string $publicKeyHex = null): array
    {
        $cleanKey = trim($key);

        // Strip optional prefix
        if (str_starts_with($cleanKey, 'SKYSYS-LIC-')) {
            $cleanKey = substr($cleanKey, strlen('SKYSYS-LIC-'));
        }

        $parts = explode('.', $cleanKey);
        if (count($parts) !== 2) {
            return [
                'valid' => false,
                'status' => 'invalid_format',
                'status_label' => 'Invalid License Key Format',
                'edition' => 'Invalid Key',
                'modules' => ['membership'],
                'is_expired' => false,
                'raw_key' => $key,
            ];
        }

        [$b64Payload, $signature] = $parts;
        $signature = trim($signature);
        $payloadJson = base64_decode($b64Payload, true);

        if ($payloadJson === false) {
            return [
                'valid' => false,
                'status' => 'invalid_payload',
                'status_label' => 'Malformed License Payload',
                'edition' => 'Invalid Key',
                'modules' => ['membership'],
                'is_expired' => false,
                'raw_key' => $key,
            ];
        }

        $payload = json_decode($payloadJson, true);
        if (! is_array($payload) || ! isset($payload['modules']) || ! is_array($payload['modules'])) {
            return [
                'valid' => false,
                'status' => 'corrupted_payload',
                'status_label' => 'Corrupted License Data',
                'edition' => 'Invalid Key',
                'modules' => ['membership'],
                'is_expired' => false,
                'raw_key' => $key,
            ];
        }

        // Validate cryptographic signature (Ed25519 128-hex preferred, optional explicit legacy HMAC 64-hex)
        $signatureValid = false;

        if (ctype_xdigit($signature) && strlen($signature) === self::ED25519_SIGNATURE_BYTES * 2) {
            $sigBin = @hex2bin($signature);
            $resolvedPubHex = trim((string) ($publicKeyHex ?? config('club.licensing.public_key') ?: self::SKYSYS_PUBLIC_KEY_HEX));
            $pubBin = (ctype_xdigit($resolvedPubHex) && strlen($resolvedPubHex) === self::ED25519_PUBLIC_KEY_BYTES * 2)
                ? @hex2bin($resolvedPubHex)
                : false;

            if ($sigBin !== false && $pubBin !== false) {
                if (function_exists('sodium_crypto_sign_verify_detached')) {
                    $signatureValid = sodium_crypto_sign_verify_detached($sigBin, $payloadJson, $pubBin);
                } elseif (class_exists(\ParagonIE_Sodium_Compat::class)) {
                    $signatureValid = \ParagonIE_Sodium_Compat::crypto_sign_verify_detached($sigBin, $payloadJson, $pubBin);
                }
            }
        } elseif (ctype_xdigit($signature) && strlen($signature) === 64) {
            $legacySecret = $secret ?? static::getLegacyHmacSecret();
            if (! empty($legacySecret)) {
                $expectedSignature = hash_hmac('sha256', $payloadJson, $legacySecret);
                $signatureValid = hash_equals($expectedSignature, strtolower($signature));
            }
        }

        if (! $signatureValid) {
            return [
                'valid' => false,
                'status' => 'signature_mismatch',
                'status_label' => 'Digital Signature Verification Failed (Tampered)',
                'edition' => $payload['edition'] ?? 'Tampered License',
                'club_name' => $payload['club_name'] ?? 'Unknown',
                'modules' => ['membership'],
                'is_expired' => false,
                'raw_key' => $key,
            ];
        }

        // Enforce system_id binding in production (wildcard '*' allowed for staging/demo)
        $payloadSystemId = trim((string) ($payload['system_id'] ?? ''));
        if ($payloadSystemId !== '*' && app()->environment('production')) {
            if ($payloadSystemId === '' || strtoupper($payloadSystemId) !== strtoupper(static::getSystemId())) {
                return [
                    'valid' => false,
                    'status' => 'system_id_mismatch',
                    'status_label' => 'License Bound to Another System ID',
                    'edition' => $payload['edition'] ?? 'Mismatched License',
                    'club_name' => $payload['club_name'] ?? config('club.name'),
                    'licensee' => $payload['licensee'] ?? 'Licensed Club',
                    'system_id' => $payloadSystemId,
                    'modules' => ['membership'],
                    'is_expired' => false,
                    'raw_key' => $key,
                ];
            }
        }

        // Check license type and expiration
        $isPerpetual = empty($payload['expires_at']) || ($payload['license_type'] ?? '') === 'perpetual';
        $expiresAt = (! empty($payload['expires_at'])) ? Carbon::parse($payload['expires_at']) : null;
        $isExpired = $expiresAt ? $expiresAt->isPast() : false;
        $daysRemaining = $expiresAt ? max(0, (int) Carbon::now()->diffInDays($expiresAt, false)) : null;

        // If an expiration date is explicitly passed and has lapsed, the license has expired
        if ($isExpired) {
            $isPerpetual = false;
        }

        // Check AMC (Annual Maintenance Contract)
        $amcValidUntil = isset($payload['amc_valid_until']) ? Carbon::parse($payload['amc_valid_until']) : null;
        $isAmcExpired = $amcValidUntil ? $amcValidUntil->isPast() : false;
        $amcDaysRemaining = $amcValidUntil ? max(0, (int) Carbon::now()->diffInDays($amcValidUntil, false)) : null;

        if ($isExpired) {
            return [
                'valid' => false,
                'status' => 'expired',
                'status_label' => 'Subscription License Expired',
                'license_type' => 'subscription',
                'is_perpetual' => false,
                'edition' => $payload['edition'] ?? 'Expired License',
                'club_name' => $payload['club_name'] ?? config('club.name'),
                'licensee' => $payload['licensee'] ?? 'Licensed Club',
                'system_id' => $payloadSystemId !== '' ? $payloadSystemId : null,
                'issued_at' => $payload['issued_at'] ?? null,
                'expires_at' => $payload['expires_at'] ?? null,
                'days_remaining' => 0,
                'is_expired' => true,
                'amc_valid_until' => $payload['amc_valid_until'] ?? null,
                'amc_days_remaining' => $amcDaysRemaining,
                'is_amc_expired' => $isAmcExpired,
                'modules' => ['membership'], // Drop to core on expiry
                'limits' => $payload['limits'] ?? [],
                'raw_key' => $key,
            ];
        }

        // Ensure core membership is always included
        $modules = array_values(array_unique(array_merge(['membership'], $payload['modules'])));

        $statusLabel = $isPerpetual
            ? ($isAmcExpired ? 'Perpetual License (AMC Renewal Due)' : 'Perpetual License (AMC Active)')
            : 'Active Certified License';

        return [
            'valid' => true,
            'status' => $isAmcExpired ? 'amc_due' : 'active',
            'status_label' => $statusLabel,
            'license_type' => $isPerpetual ? 'perpetual' : 'subscription',
            'is_perpetual' => $isPerpetual,
            'edition' => $payload['edition'] ?? 'Custom Commercial Edition',
            'club_name' => $payload['club_name'] ?? config('club.name'),
            'club_code' => $payload['club_code'] ?? config('club.short_name'),
            'licensee' => $payload['licensee'] ?? 'Licensed Club',
            'system_id' => $payloadSystemId !== '' ? $payloadSystemId : null,
            'issued_at' => $payload['issued_at'] ?? null,
            'expires_at' => $expiresAt?->toDateString(),
            'days_remaining' => $daysRemaining,
            'amc_valid_until' => $amcValidUntil?->toDateString(),
            'amc_days_remaining' => $amcDaysRemaining,
            'is_amc_expired' => $isAmcExpired,
            'is_expired' => false,
            'modules' => $modules,
            'limits' => $payload['limits'] ?? [],
            'raw_key' => $key,
        ];
    }

    /**
     * Generate a signed license key for testing/tooling when supplied an Ed25519 secret key (128-hex)
     * or an explicit legacy HMAC secret.
     */
    public static function generateLicenseKey(array $payload, ?string $secretOrPrivateKey = null): string
    {
        $signingKey = $secretOrPrivateKey ?? static::getLegacyHmacSecret();

        if (empty($signingKey)) {
            throw new \RuntimeException('No signing key provided. Issue commercial keys via Skysys Licensing Hub or pass an Ed25519 private key.');
        }

        $defaults = [
            'club_name' => config('club.name', 'Malabar Club'),
            'club_code' => config('club.short_name', 'MC'),
            'licensee' => config('club.name', 'Malabar Club Secretariat'),
            'system_id' => static::getSystemId(),
            'edition' => 'Enterprise Clubhouse Suite',
            'issued_at' => Carbon::now()->toDateString(),
            'expires_at' => null, // Perpetual lifetime ownership by default
            'amc_valid_until' => Carbon::now()->addYear()->toDateString(),
            'modules' => array_keys(static::MODULES),
            'limits' => [
                'max_members' => 5000,
                'max_pos_terminals' => 10,
            ],
        ];

        $merged = array_merge($defaults, $payload);
        if (! isset($merged['license_type'])) {
            $merged['license_type'] = ! empty($merged['expires_at']) ? 'subscription' : 'perpetual';
        }
        $payloadJson = json_encode($merged, JSON_UNESCAPED_SLASHES);
        $b64Payload = base64_encode($payloadJson);

        if (ctype_xdigit($signingKey) && strlen($signingKey) === self::ED25519_SECRET_KEY_BYTES * 2) {
            $secretBin = hex2bin($signingKey);
            if (function_exists('sodium_crypto_sign_detached')) {
                $signature = bin2hex(sodium_crypto_sign_detached($payloadJson, $secretBin));
            } elseif (class_exists(\ParagonIE_Sodium_Compat::class)) {
                $signature = bin2hex(\ParagonIE_Sodium_Compat::crypto_sign_detached($payloadJson, $secretBin));
            } else {
                throw new \RuntimeException('Ed25519 signing requires ext-sodium or paragonie/sodium_compat.');
            }
        } else {
            $signature = hash_hmac('sha256', $payloadJson, $signingKey);
        }

        return "SKYSYS-LIC-{$b64Payload}.{$signature}";
    }

    /**
     * Install a new license key into the application.
     */
    public static function installLicenseKey(string $key): array
    {
        $verification = static::verifyLicenseKey($key);

        if (! $verification['valid']) {
            return [
                'success' => false,
                'message' => 'License verification failed: ' . $verification['status_label'],
                'details' => $verification,
            ];
        }

        // Clear any prior revocation flag and store the verified key
        SystemSetting::where('key', 'club_license_revoked_reason')->delete();
        Cache::forget('system_setting.club_license_revoked_reason');
        SystemSetting::set('club_license_key', trim($key), 'licensing');

        // Clear cached license info
        Cache::forget('club_os_license_info');

        Log::info('Club OS product license updated successfully', [
            'edition' => $verification['edition'],
            'licensee' => $verification['licensee'] ?? null,
            'expires_at' => $verification['expires_at'] ?? null,
            'modules' => $verification['modules'] ?? [],
        ]);

        return [
            'success' => true,
            'message' => "License for '{$verification['edition']}' installed successfully! " . count($verification['modules']) . " modules unlocked.",
            'details' => $verification,
        ];
    }

    /**
     * Activate this Club OS installation against the Skysys Licensing Hub using a short activation code.
     */
    public static function activateWithCode(string $activationCode): array
    {
        $cleanCode = trim($activationCode);
        if ($cleanCode === '') {
            return [
                'success' => false,
                'message' => 'Please enter a valid Skysys activation code.',
            ];
        }

        $endpoint = static::getHubUrl() . '/api/v1/licenses/activate';

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->post($endpoint, [
                    'activation_code' => $cleanCode,
                    'system_id' => static::getSystemId(),
                    'club_code' => (string) config('club.short_name', 'MC'),
                    'app_version' => static::getAppVersion(),
                    'server_domain' => static::getServerDomain(),
                ]);
        } catch (\Throwable $e) {
            Log::warning('Skysys Licensing Hub activation connection failed', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Unable to reach Skysys Licensing Hub. Check internet connectivity or use offline license key entry.',
            ];
        }

        $data = $response->json() ?? [];

        if (! $response->successful()) {
            $errorMsg = $data['message'] ?? $data['error'] ?? "Activation rejected by licensing hub (HTTP {$response->status()}).";

            return [
                'success' => false,
                'status_code' => $response->status(),
                'message' => $errorMsg,
            ];
        }

        $licenseKey = trim((string) ($data['license_key'] ?? ''));
        if ($licenseKey === '') {
            return [
                'success' => false,
                'message' => 'Licensing hub response did not include a license key.',
            ];
        }

        $installResult = static::installLicenseKey($licenseKey);
        if (! $installResult['success']) {
            return $installResult;
        }

        if (! empty($data['sync_token'])) {
            static::setSyncToken((string) $data['sync_token']);
        }

        SystemSetting::set('club_license_last_synced_at', Carbon::now()->toIso8601String(), 'licensing');
        Cache::forget('club_os_license_info');

        return [
            'success' => true,
            'message' => $installResult['message'],
            'details' => static::getLicenseInfo(),
            'data' => $data,
        ];
    }

    /**
     * Synchronize license updates, AMC renewals, or revocations with Skysys Licensing Hub.
     * Always fails gracefully on network outages so offline clubs are never disrupted.
     */
    public static function syncWithHub(): array
    {
        $syncToken = static::getSyncToken();
        if (empty($syncToken)) {
            return [
                'success' => true,
                'action' => 'skipped',
                'message' => 'Online sync token is not configured (running in offline/manual mode).',
            ];
        }

        $endpoint = static::getHubUrl() . '/api/v1/licenses/sync';
        $currentKey = static::getRawLicenseKey();
        $currentKeyHash = $currentKey ? hash('sha256', trim($currentKey)) : '';

        try {
            $response = Http::timeout(5)
                ->withToken($syncToken)
                ->acceptJson()
                ->post($endpoint, [
                    'system_id' => static::getSystemId(),
                    'current_key_hash' => $currentKeyHash,
                    'app_version' => static::getAppVersion(),
                    'metrics' => static::collectUsageMetrics(),
                ]);
        } catch (\Throwable $e) {
            Log::warning('Skysys license sync skipped due to network error', [
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'action' => 'offline',
                'message' => 'Unable to reach Skysys Licensing Hub; continuing with locally cached license.',
            ];
        }

        $data = $response->json() ?? [];

        if (! $response->successful()) {
            $errorMsg = $data['message'] ?? $data['error'] ?? "License sync returned HTTP {$response->status()}.";
            Log::warning('Skysys license sync non-success response', [
                'status' => $response->status(),
                'message' => $errorMsg,
            ]);

            return [
                'success' => false,
                'action' => 'error',
                'status_code' => $response->status(),
                'message' => $errorMsg,
            ];
        }

        $action = strtolower((string) ($data['action'] ?? 'unchanged'));
        SystemSetting::set('club_license_last_synced_at', Carbon::now()->toIso8601String(), 'licensing');

        if ($action === 'update') {
            $newKey = trim((string) ($data['license_key'] ?? ''));
            if ($newKey === '') {
                return [
                    'success' => false,
                    'action' => 'error',
                    'message' => 'Hub signaled update without providing a license_key.',
                ];
            }

            $installResult = static::installLicenseKey($newKey);
            if (! $installResult['success']) {
                return [
                    'success' => false,
                    'action' => 'error',
                    'message' => $installResult['message'],
                ];
            }

            return [
                'success' => true,
                'action' => 'update',
                'message' => 'License updated from Skysys Hub: ' . $installResult['message'],
                'details' => static::getLicenseInfo(),
            ];
        }

        if ($action === 'revoke') {
            $reason = trim((string) ($data['reason'] ?? 'Revoked by Skysys Licensing Hub.'));
            static::revokeInstalledLicense($reason);

            Log::warning('Club OS license revoked via Skysys Licensing Hub sync', ['reason' => $reason]);

            return [
                'success' => true,
                'action' => 'revoke',
                'message' => 'License has been revoked: ' . $reason,
                'details' => static::getLicenseInfo(),
            ];
        }

        Cache::forget('club_os_license_info');

        return [
            'success' => true,
            'action' => 'unchanged',
            'message' => 'License is up to date.',
            'details' => static::getLicenseInfo(),
        ];
    }

    /**
     * Mark license revoked and drop active license key so Club OS falls back to Core membership.
     */
    public static function revokeInstalledLicense(string $reason = 'License revoked by Skysys Licensing Hub.'): void
    {
        SystemSetting::where('key', 'club_license_key')->delete();
        Cache::forget('system_setting.club_license_key');
        SystemSetting::set('club_license_revoked_reason', $reason, 'licensing');
        Cache::forget('club_os_license_info');
    }

    /**
     * Remove the currently installed license key from system settings (reverts to default evaluation/fallback).
     */
    public static function removeInstalledLicenseKey(): void
    {
        SystemSetting::whereIn('key', [
            'club_license_key',
            'club_license_revoked_reason',
            'club_license_sync_token',
            'club_license_last_synced_at',
        ])->delete();
        Cache::forget('system_setting.club_license_key');
        Cache::forget('system_setting.club_license_revoked_reason');
        Cache::forget('system_setting.club_license_sync_token');
        Cache::forget('system_setting.club_license_last_synced_at');
        Cache::forget('club_os_license_info');
    }

    /**
     * Store the sync bearer token encrypted in system settings.
     */
    public static function setSyncToken(string $token): void
    {
        SystemSetting::set('club_license_sync_token', Crypt::encryptString(trim($token)), 'licensing');
        Cache::forget('club_os_license_info');
    }

    /**
     * Retrieve the decrypted sync bearer token, if present.
     */
    public static function getSyncToken(): ?string
    {
        $stored = SystemSetting::get('club_license_sync_token');
        if (empty($stored)) {
            return null;
        }

        try {
            return Crypt::decryptString((string) $stored);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether an online sync token is stored on this installation.
     */
    public static function hasSyncToken(): bool
    {
        return ! empty(static::getSyncToken());
    }

    /**
     * Remove stored online sync token and timestamp.
     */
    public static function clearSyncToken(): void
    {
        SystemSetting::whereIn('key', ['club_license_sync_token', 'club_license_last_synced_at'])->delete();
        Cache::forget('system_setting.club_license_sync_token');
        Cache::forget('system_setting.club_license_last_synced_at');
        Cache::forget('club_os_license_info');
    }

    /**
     * Retrieve the last successful sync ISO timestamp, if recorded.
     */
    public static function getLastSyncedAt(): ?string
    {
        $ts = SystemSetting::get('club_license_last_synced_at');

        return ! empty($ts) ? (string) $ts : null;
    }

    /**
     * Resolve the configured Skysys Licensing Hub base URL.
     */
    public static function getHubUrl(): string
    {
        return rtrim((string) config('club.licensing.hub_url', 'https://license.skysysonline.com'), '/');
    }

    /**
     * Unique installation / System ID used when requesting a commercial license key.
     */
    public static function getSystemId(): string
    {
        $fingerprint = config('app.key', 'club-os') . '|' . config('club.name', 'Malabar Club');

        return strtoupper(substr(hash('sha256', $fingerprint), 0, 16));
    }

    /**
     * Resolve legacy HMAC secret ONLY if explicitly configured (never falls back to APP_KEY).
     */
    protected static function getLegacyHmacSecret(): ?string
    {
        $secret = config('club.licensing.secret');

        return ! empty($secret) ? (string) $secret : null;
    }

    protected static function getAppVersion(): string
    {
        return (string) config('club.version', app()->version());
    }

    protected static function getServerDomain(): string
    {
        try {
            if (app()->bound('request') && request() && request()->getHost()) {
                return request()->getHost();
            }
        } catch (\Throwable) {
        }

        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
    }

    /**
     * Collect basic non-PII operational telemetry counts for sync heartbeats.
     *
     * @return array<string, int>
     */
    protected static function collectUsageMetrics(): array
    {
        $activeMembers = 0;
        $posBillsToday = 0;

        try {
            $activeMembers = Member::where('status', 'active')->count();
            $posBillsToday = Bill::whereDate('created_at', today())->where('status', 'paid')->count();
        } catch (\Throwable) {
        }

        return [
            'total_active_members' => $activeMembers,
            'total_pos_bills_today' => $posBillsToday,
        ];
    }
}
