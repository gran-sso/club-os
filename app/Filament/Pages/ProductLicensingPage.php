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

    public bool $showInstallModal = false;

    public ?string $validationError = null;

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
