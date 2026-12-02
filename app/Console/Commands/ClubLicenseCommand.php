<?php

namespace App\Console\Commands;

use App\Domain\Shared\Services\LicenseManager;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ClubLicenseCommand extends Command
{
    protected $signature = 'club:license
        {action=status : Action to perform: status, activate, sync, generate, install, verify, reset}
        {--key= : The license key string (for install or verify)}
        {--code= : Activation code (for activate) or short club code (for generate)}
        {--modules= : Comma-separated module IDs or "all" (for generate)}
        {--edition= : Commercial edition name (for generate)}
        {--club= : Club / Licensee name (for generate)}
        {--expires= : Subscription expiry date YYYY-MM-DD (omit or pass --perpetual for perpetual license)}
        {--perpetual : Issue as a lifetime perpetual license (default)}
        {--amc= : AMC validity date YYYY-MM-DD or "+1 year" (for generate)}
        {--secret= : Ed25519 private key (128 hex) or legacy HMAC secret (for generate/verify)}';

    protected $description = 'Inspect, activate, sync, verify, or install Skysys Club OS commercial product license keys.';

    public function handle(): int
    {
        $action = strtolower((string) $this->argument('action'));

        return match ($action) {
            'status' => $this->showStatus(),
            'activate' => $this->activateWithCode(),
            'sync' => $this->syncWithHub(),
            'generate' => $this->generateKey(),
            'install' => $this->installKey(),
            'verify' => $this->verifyKey(),
            'reset' => $this->resetLicense(),
            default => $this->invalidAction($action),
        };
    }

    protected function showStatus(): int
    {
        $info = LicenseManager::getLicenseInfo();
        $systemId = LicenseManager::getSystemId();
        $catalog = LicenseManager::MODULES;
        $activeModules = $info['modules'] ?? ['membership'];

        $this->newLine();
        $this->line('<fg=cyan;options=bold>=========================================================</>');
        $this->line('<fg=cyan;options=bold>         SKYSYS CLUB OS - PRODUCT LICENSING STATUS       </>');
        $this->line('<fg=cyan;options=bold>=========================================================</>');

        $this->table(
            ['Property', 'Value'],
            [
                ['System ID', $systemId],
                ['Status', $info['status_label'] ?? $info['status']],
                ['License Type', !empty($info['is_perpetual']) ? 'Perpetual (Lifetime Ownership)' : 'Subscription'],
                ['Edition', $info['edition'] ?? 'Unknown'],
                ['Licensee', $info['licensee'] ?? config('club.name')],
                ['Club Code', $info['club_code'] ?? config('club.short_name')],
                ['Issued At', $info['issued_at'] ?? 'N/A'],
                ['Software Expiry', $info['expires_at'] ?? 'Never (Lifetime Perpetual)'],
                ['AMC Active Until', $info['amc_valid_until'] ?? 'N/A'],
                ['AMC Status', isset($info['amc_days_remaining']) ? (!empty($info['is_amc_expired']) ? '<fg=yellow;options=bold>AMC Renewal Due</>' : "{$info['amc_days_remaining']} days remaining") : 'N/A'],
                ['Online Auto-Sync', !empty($info['has_sync_token']) ? '<fg=green>Linked (' . LicenseManager::getHubUrl() . ')</>' : 'Manual / Air-Gapped'],
                ['Last Synced At', $info['last_synced_at'] ?? 'Never'],
                ['Active Modules', count($activeModules) . ' / ' . count($catalog) . ' unlocked'],
            ]
        );

        $this->newLine();
        $this->line('<fg=yellow;options=bold>Module Catalog & License Entitlements:</>');

        $rows = [];
        foreach ($catalog as $id => $module) {
            $isActive = in_array($id, $activeModules, true);
            $rows[] = [
                $id,
                $module['name'],
                $module['tier'],
                $module['category'],
                $isActive ? '<fg=green;options=bold>ACTIVE</>' : '<fg=red;options=bold>LOCKED</>',
            ];
        }

        $this->table(['Module ID', 'Module Name', 'Tier', 'Category', 'Status'], $rows);
        $this->newLine();

        return self::SUCCESS;
    }

    protected function generateKey(): int
    {
        $modulesInput = (string) ($this->option('modules') ?? 'all');
        $catalog = LicenseManager::MODULES;

        if ($modulesInput === 'all' || empty($modulesInput)) {
            $modules = array_keys($catalog);
        } else {
            $modules = array_filter(array_map('trim', explode(',', $modulesInput)));
            // Validate module IDs
            foreach ($modules as $m) {
                if (! isset($catalog[$m])) {
                    $this->error("Unknown module ID '{$m}'. Available: " . implode(', ', array_keys($catalog)));

                    return self::FAILURE;
                }
            }
        }

        $isPerpetual = $this->option('perpetual') || ! $this->option('expires');
        $expiresAt = null;
        if (! $isPerpetual && $this->option('expires')) {
            try {
                $expiresAt = Carbon::parse((string) $this->option('expires'))->toDateString();
            } catch (\Throwable $e) {
                $this->error("Invalid expires date: {$this->option('expires')}");

                return self::FAILURE;
            }
        }

        $amcInput = (string) ($this->option('amc') ?? '+1 year');
        try {
            $amcValidUntil = Carbon::parse($amcInput)->toDateString();
        } catch (\Throwable $e) {
            $this->error("Invalid amc date: {$amcInput}");

            return self::FAILURE;
        }

        $payload = [
            'club_name' => (string) ($this->option('club') ?? config('club.name', 'Malabar Club')),
            'club_code' => (string) ($this->option('code') ?? config('club.short_name', 'MC')),
            'licensee' => (string) ($this->option('club') ?? config('club.name', 'Malabar Club Secretariat')),
            'edition' => (string) ($this->option('edition') ?? 'Custom Commercial Edition'),
            'license_type' => $isPerpetual ? 'perpetual' : 'subscription',
            'issued_at' => Carbon::now()->toDateString(),
            'expires_at' => $expiresAt,
            'amc_valid_until' => $amcValidUntil,
            'modules' => $modules,
            'limits' => [
                'max_members' => 5000,
                'max_pos_terminals' => 10,
            ],
        ];

        $secret = $this->option('secret');
        try {
            $licenseKey = LicenseManager::generateLicenseKey($payload, $secret);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Official Skysys Club OS License Key Generated Successfully:');
        $this->line("<fg=yellow;options=bold>{$licenseKey}</>");
        $this->newLine();

        $this->line("Edition:        <fg=cyan>{$payload['edition']}</>");
        $this->line("Licensee:       <fg=cyan>{$payload['licensee']}</>");
        $this->line("License Type:   <fg=cyan>" . ($isPerpetual ? 'Perpetual (Lifetime Ownership)' : 'Subscription') . "</>");
        $this->line("AMC Valid Till: <fg=cyan>{$payload['amc_valid_until']}</>");
        $this->line('Modules (' . count($modules) . '):  <fg=cyan>' . implode(', ', $modules) . '</>');
        $this->newLine();

        return self::SUCCESS;
    }

    protected function installKey(): int
    {
        $key = (string) $this->option('key');

        if (empty($key)) {
            $key = (string) $this->ask('Please enter or paste the Skysys license key');
        }

        if (empty($key)) {
            $this->error('License key cannot be empty.');

            return self::FAILURE;
        }

        $result = LicenseManager::installLicenseKey($key);

        if (! $result['success']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);
        $this->showStatus();

        return self::SUCCESS;
    }

    protected function verifyKey(): int
    {
        $key = (string) $this->option('key');

        if (empty($key)) {
            $key = (string) $this->ask('Please enter the license key to verify');
        }

        if (empty($key)) {
            $this->error('License key cannot be empty.');

            return self::FAILURE;
        }

        $secret = $this->option('secret');
        $result = LicenseManager::verifyLicenseKey($key, $secret);

        $this->newLine();
        if ($result['valid']) {
            $this->info("✓ VALID LICENSE: {$result['status_label']}");
            $this->line("Edition:   {$result['edition']}");
            $this->line("Licensee:  {$result['licensee']}");
            $this->line("Expires:   {$result['expires_at']} ({$result['days_remaining']} days remaining)");
            $this->line('Modules:   ' . implode(', ', $result['modules']));
        } else {
            $this->error("✗ INVALID LICENSE: {$result['status_label']}");
            $this->line("Status code: {$result['status']}");
        }
        $this->newLine();

        return $result['valid'] ? self::SUCCESS : self::FAILURE;
    }

    protected function activateWithCode(): int
    {
        $code = (string) $this->option('code');

        if (empty($code)) {
            $code = (string) $this->ask('Please enter your Skysys Activation Code (e.g. MC-PROD-XXXX-XXXX)');
        }

        if (empty(trim($code))) {
            $this->error('Activation code cannot be empty.');

            return self::FAILURE;
        }

        $this->info('Contacting Skysys Licensing Hub (' . LicenseManager::getHubUrl() . ')...');
        $result = LicenseManager::activateWithCode($code);

        if (! $result['success']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);
        $this->showStatus();

        return self::SUCCESS;
    }

    protected function syncWithHub(): int
    {
        $result = LicenseManager::syncWithHub();
        $action = $result['action'] ?? 'unknown';

        if ($action === 'skipped') {
            $this->line($result['message']);

            return self::SUCCESS;
        }

        if ($action === 'offline') {
            $this->warn($result['message']);

            return self::SUCCESS;
        }

        if (! $result['success']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);

        if (in_array($action, ['update', 'revoke'], true)) {
            $this->showStatus();
        }

        return self::SUCCESS;
    }

    protected function resetLicense(): int
    {
        LicenseManager::removeInstalledLicenseKey();
        $this->info('Custom license key removed. Restored to environment default licensing.');
        $this->showStatus();

        return self::SUCCESS;
    }

    protected function invalidAction(string $action): int
    {
        $this->error("Unknown action '{$action}'. Supported: status, activate, sync, generate, install, verify, reset.");

        return self::FAILURE;
    }
}
