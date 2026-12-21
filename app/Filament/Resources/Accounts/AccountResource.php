<?php

namespace App\Filament\Resources\Accounts;

use App\Domain\Finance\Models\Account;
use App\Domain\Shared\Enums\AccountType;
use App\Domain\Shared\Services\LicenseManager;
use App\Filament\Resources\Accounts\Pages\CreateAccount;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Accounts\Schemas\AccountForm;
use App\Filament\Resources\Accounts\Tables\AccountsTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AccountResource extends Resource
{
    protected static ?string $model = Account::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|\UnitEnum|null $navigationGroup = 'Finance & Audit Ledger';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Chart of Accounts';

    protected static ?string $modelLabel = 'GL Account / Expense Head';

    protected static ?string $pluralModelLabel = 'Chart of Accounts & Expense Heads';

    protected static ?string $recordTitleAttribute = 'name';

    protected static int $globalSearchResultsLimit = 5;

    protected static ?int $globalSearchSort = 15;

    /**
     * When full Accounting is not licensed but Counter POS is active (e.g. F&B Edition),
     * restrict this resource strictly to Petty Cash / Operating Expense Categories (type = expense).
     */
    public static function isExpenseHeadOnlyMode(): bool
    {
        return ! LicenseManager::isActive('accounting') && LicenseManager::isActive('pos_counter');
    }

    public static function getNavigationLabel(): string
    {
        return static::isExpenseHeadOnlyMode() ? 'Expense Categories' : 'Chart of Accounts';
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return static::isExpenseHeadOnlyMode() ? 'Club Master Setup' : 'Finance & Audit Ledger';
    }

    public static function getNavigationIcon(): string|BackedEnum|null
    {
        return static::isExpenseHeadOnlyMode() ? Heroicon::OutlinedTag : Heroicon::OutlinedScale;
    }

    public static function getModelLabel(): string
    {
        return static::isExpenseHeadOnlyMode() ? 'Expense Category (GL Head)' : 'GL Account / Expense Head';
    }

    public static function getPluralModelLabel(): string
    {
        return static::isExpenseHeadOnlyMode() ? 'Petty Cash Expense Categories' : 'Chart of Accounts & Expense Heads';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        if (static::isExpenseHeadOnlyMode()) {
            $query->where('type', AccountType::EXPENSE->value);
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return AccountForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AccountsTable::configure($table);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'name', 'category', 'description'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        /** @var Account $record */
        return "GL Account: {$record->name} (#{$record->code})";
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Account $record */
        return [
            'Code' => $record->code,
            'Type' => ucfirst($record->type instanceof \BackedEnum ? $record->type->value : (string) $record->type),
            'Group' => $record->category ?? 'General',
            'Status' => $record->is_active ? 'Active' : 'Inactive',
        ];
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return static::getUrl('edit', ['record' => $record]);
    }

    public static function canViewAny(): bool
    {
        if (! LicenseManager::isActive('accounting') && ! LicenseManager::isActive('pos_counter')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['accounts.view', 'accounts.manage']));
    }

    public static function canCreate(): bool
    {
        if (! LicenseManager::isActive('accounting') && ! LicenseManager::isActive('pos_counter')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('accounts.manage'));
    }

    public static function canEdit(Model $record): bool
    {
        /** @var Account $record */
        if (static::isExpenseHeadOnlyMode() && ! static::isExpenseAccount($record)) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('accounts.manage'));
    }

    public static function canDelete(Model $record): bool
    {
        /** @var Account $record */
        if (static::isExpenseHeadOnlyMode() && ! static::isExpenseAccount($record)) {
            return false;
        }

        $user = auth()->user();

        if ($record->is_system) {
            return false;
        }

        return (bool) ($user && $user->hasClubPermission('accounts.manage'));
    }

    private static function isExpenseAccount(Account $record): bool
    {
        $type = $record->type instanceof AccountType
            ? $record->type
            : AccountType::tryFrom((string) $record->type);

        return $type === AccountType::EXPENSE;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAccounts::route('/'),
            'create' => CreateAccount::route('/create'),
            'edit' => EditAccount::route('/{record}/edit'),
        ];
    }
}

