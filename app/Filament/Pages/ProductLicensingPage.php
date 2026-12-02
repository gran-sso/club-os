<?php

namespace App\Filament\Pages;

use App\Domain\Shared\Services\LicenseManager;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

class ProductLicensingPage extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'System & Access Control';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Product Licensing';

    protected static ?string $title = 'Master Product Licensing & Module Control';

    protected static ?string $slug = 'product-licensing';

    protected string $view = 'filament.pages.product-licensing';

    public array $licenseInfo = [];

    public array $modulesCatalog = [];

    public string $systemId = '';

    public string $licenseKeyInput = '';

    public string $activationCodeInput = '';

    public bool $showInstallModal = false;

    public bool $showActivateModal = false;

    public ?string $validationError = null;

    public ?string $activationError = null;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return (bool) ($user && ($user->isSuperAdmin() || $user->hasClubPermission('settings.manage')));
    }

    public function mount(): void
    {
        $this->refreshLicenseState();
    }

    public function refreshLicenseState(): void
    {
        $this->licenseInfo = LicenseManager::getLicenseInfo();
        $this->modulesCatalog = LicenseManager::MODULES;
        $this->systemId = LicenseManager::getSystemId();
    }

    public function openInstallModal(): void
    {
        $this->licenseKeyInput = '';
        $this->validationError = null;
        $this->showInstallModal = true;
    }

    public function closeInstallModal(): void
    {
        $this->showInstallModal = false;
        $this->validationError = null;
    }

    public function installKey(): void
    {
        $trimmedKey = trim($this->licenseKeyInput);

        if (empty($trimmedKey)) {
            $this->validationError = 'Please paste a valid Skysys Club OS license key.';
            Notification::make()
                ->title('Missing License Key')
                ->body($this->validationError)
                ->danger()
                ->send();

            return;
        }

        $result = LicenseManager::installLicenseKey($trimmedKey);

        if (! $result['success']) {
            $this->validationError = $result['message'];
            Notification::make()
                ->title('Activation Failed')
                ->body($result['message'])
                ->danger()
                ->send();

            return;
        }

        $this->showInstallModal = false;
        $this->validationError = null;
        $this->refreshLicenseState();

        Notification::make()
            ->title('License Key Installed')
            ->body($result['message'])
            ->success()
            ->send();
    }

    public function openActivateModal(): void
    {
        $this->activationCodeInput = '';
        $this->activationError = null;
        $this->showActivateModal = true;
    }

    public function closeActivateModal(): void
    {
        $this->showActivateModal = false;
        $this->activationError = null;
    }

    public function activateWithCode(): void
    {
        $trimmedCode = trim($this->activationCodeInput);

        if ($trimmedCode === '') {
            $this->activationError = 'Please enter a valid Skysys activation code (e.g. MC-PROD-XXXX).';
            Notification::make()
                ->title('Missing Activation Code')
                ->body($this->activationError)
                ->danger()
                ->send();

            return;
        }

        $result = LicenseManager::activateWithCode($trimmedCode);

        if (! $result['success']) {
            $this->activationError = $result['message'];
            Notification::make()
                ->title('Online Activation Failed')
                ->body($result['message'])
                ->danger()
                ->send();

            return;
        }

        $this->showActivateModal = false;
        $this->activationError = null;
        $this->refreshLicenseState();

        Notification::make()
            ->title('Online Activation Complete')
            ->body($result['message'])
            ->success()
            ->send();
    }

    public function syncNow(): void
    {
        $result = LicenseManager::syncWithHub();
        $this->refreshLicenseState();

        $action = $result['action'] ?? 'unknown';

        if (in_array($action, ['update', 'unchanged'], true)) {
            Notification::make()
                ->title($action === 'update' ? 'License Updated' : 'License Up to Date')
                ->body($result['message'])
                ->success()
                ->send();

            return;
        }

        if ($action === 'revoke') {
            Notification::make()
                ->title('License Revoked')
                ->body($result['message'])
                ->danger()
                ->send();

            return;
        }

        if (in_array($action, ['skipped', 'offline'], true)) {
            Notification::make()
                ->title($action === 'offline' ? 'Hub Unreachable (Offline Mode)' : 'Sync Skipped')
                ->body($result['message'])
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Sync Error')
            ->body($result['message'] ?? 'Unable to synchronize license.')
            ->danger()
            ->send();
    }

    public function resetToDefault(): void
    {
        LicenseManager::removeInstalledLicenseKey();
        $this->refreshLicenseState();

        Notification::make()
            ->title('License Reset')
            ->body('Application restored to default environment licensing mode.')
            ->info()
            ->send();
    }
}
