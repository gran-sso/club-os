<?php

namespace App\Domain\Shared\Services;

use App\Domain\Shared\Models\SystemSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class LicenseManager
{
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
            'name' => 'Guest Rooms & Accommodation',
            'category' => 'Hospitality & Lodging',
            'description' => 'Visual room rack matrix (Rooms 101–105), guest reservations, check-in/out workflows, and folio billing to bar or room.',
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
     * Retrieve full license information, checking database, file, and evaluation fallback.
     */
    public static function getLicenseInfo(): array
    {
        $cacheKey = 'club_os_license_info';

        return Cache::remember($cacheKey, 60, function () {
            // 1. Check database setting
            $rawKey = SystemSetting::get('club_license_key');

            // 2. Check config / .env fallback
            if (empty($rawKey)) {
                $rawKey = config('club.licensing.key');
            }

            // 3. Check storage file
            if (empty($rawKey)) {
                $licensePath = storage_path('app/license.key');
                if (file_exists($licensePath)) {
                    $rawKey = trim(file_get_contents($licensePath));
                }
            }

            if (! empty($rawKey)) {
                $verified = static::verifyLicenseKey($rawKey);
                if ($verified['valid']) {
                    return $verified;
                }

                // If a key was provided but is invalid or expired, return with status
                return $verified;
            }

            // 4. Default evaluation mode for non-production environments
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
                    'raw_key' => null,
                ];
            }

            // 5. Unlicensed production fallback: Core Membership only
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
                'raw_key' => null,
            ];
        });
    }

    /**
     * Verify a raw license key string.
     */
    public static function verifyLicenseKey(string $key, ?string $secret = null): array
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

        // Validate cryptographic signature
        $signingSecret = $secret ?? static::getSigningSecret();
        $expectedSignature = hash_hmac('sha256', $payloadJson, $signingSecret);

        if (! hash_equals($expectedSignature, $signature)) {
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
     * Generate an authentic cryptographically-signed license key for a club.
     */
    public static function generateLicenseKey(array $payload, ?string $secret = null): string
    {
        $signingSecret = $secret ?? static::getSigningSecret();

        $defaults = [
            'club_name' => config('club.name', 'Malabar Club'),
            'club_code' => config('club.short_name', 'MC'),
            'licensee' => config('club.name', 'Malabar Club Secretariat'),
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
        $signature = hash_hmac('sha256', $payloadJson, $signingSecret);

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

        // Store into system settings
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
     * Remove the currently installed license key from system settings (reverts to default evaluation/fallback).
     */
    public static function removeInstalledLicenseKey(): void
    {
        SystemSetting::where('key', 'club_license_key')->delete();
        Cache::forget('system_setting.club_license_key');
        Cache::forget('club_os_license_info');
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
     * Resolve the HMAC signature secret from configuration.
     */
    protected static function getSigningSecret(): string
    {
        $secret = config('club.licensing.secret');

        if (! empty($secret)) {
            return $secret;
        }

        return config('app.key', 'skysys-malabar-club-master-signing-secret');
    }
}
