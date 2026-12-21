<?php

namespace App\Filament\Resources\Accounts\Schemas;

use App\Domain\Finance\Models\Account;
use App\Domain\Shared\Enums\AccountType;
use App\Filament\Resources\Accounts\AccountResource;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AccountForm
{
    public static function configure(Schema $schema): Schema
    {
        $expenseOnly = AccountResource::isExpenseHeadOnlyMode();

        $typeOptions = $expenseOnly
            ? [
                AccountType::EXPENSE->value => 'Expense (5000s) — Petty Cash & Operating Expenses',
            ]
            : [
                AccountType::EXPENSE->value => 'Expense (5000s) — Utilities, Repairs, Supplies, Operations',
                AccountType::REVENUE->value => 'Revenue (4000s) — Sales, Guest Passes, Room & Sports Income',
                AccountType::ASSET->value => 'Asset (1000s) — Cash, Bank Accounts, Stores, Receivables',
                AccountType::LIABILITY->value => 'Liability (2000s) — Prepaid Advances, Vendor Payables, Taxes',
                AccountType::EQUITY->value => 'Equity (3000s) — Capital Corpus, General Reserves & Surplus',
            ];

        $categorySuggestions = [
            'Utilities & Power',
            'Repairs & Maintenance',
            'Housekeeping & Hospitality',
            'Administration & Staff',
            'F&B & Bar Operations',
            'Statutory & Professional',
            'Finance & Bank Charges',
        ];
        if (! $expenseOnly) {
            $categorySuggestions = array_merge($categorySuggestions, [
                'Current Assets',
                'Current Liabilities',
                'Operating Revenue',
                'Capital & Reserves',
            ]);
        }

        return $schema
            ->columns(1)
            ->components([
                Section::make($expenseOnly ? 'Petty Cash & Expense Category Details' : 'General Ledger & Expense Head Details')
                    ->description($expenseOnly
                        ? 'Add, rename, or deactivate expense heads shown in the Counter POS Petty Cash dropdown.'
                        : 'Define statutory general ledger accounts, operating expense heads, and revenue categories.')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(3)->schema([
                            TextInput::make('code')
                                ->label($expenseOnly ? 'Category Code' : 'Ledger Account Code')
                                ->required()
                                ->maxLength(32)
                                ->unique(ignoreRecord: true)
                                ->placeholder($expenseOnly ? 'e.g. 5160 or BAR-ICE' : 'e.g. 5110 or EXP-UTIL')
                                ->dehydrateStateUsing(fn ($state) => strtoupper(trim((string) $state)))
                                ->disabled(fn (?Account $record): bool => $record !== null && $record->is_system)
                                ->helperText($expenseOnly
                                    ? 'Unique 4-digit or short code in the 5xxx range (e.g. 5160).'
                                    : 'Unique 4-digit or alphanumeric code (1xxx Assets, 2xxx Liabilities, 4xxx Revenues, 5xxx Expenses).'),

                            TextInput::make('name')
                                ->label($expenseOnly ? 'Expense Category Name' : 'Account Name / Ledger Head')
                                ->required()
                                ->maxLength(100)
                                ->placeholder($expenseOnly ? 'e.g. Ice, Soda & Bar Mixers' : 'e.g. Electricity & Power Charges (KSEB)')
                                ->helperText($expenseOnly
                                    ? 'Shown directly in the Counter POS Petty Cash Expense Category dropdown.'
                                    : 'Official name shown on expense vouchers, P&L reports, and Tally export.'),

                            Select::make('type')
                                ->label('Accounting Classification')
                                ->options($typeOptions)
                                ->default(AccountType::EXPENSE->value)
                                ->required()
                                ->dehydrated()
                                ->disabled(fn (?Account $record): bool => $expenseOnly || ($record !== null && $record->is_system))
                                ->helperText($expenseOnly
                                    ? 'Scoped to Expense Categories on Counter POS / F&B licenses.'
                                    : 'Financial statement category governing normal debit/credit balance.'),
                        ]),

                        Grid::make(2)->schema([
                            TextInput::make('category')
                                ->label('Sub-Category / Group')
                                ->maxLength(80)
                                ->placeholder('e.g. Utilities & Power, F&B & Bar Operations, Repairs & Maintenance')
                                ->datalist($categorySuggestions)
                                ->helperText($expenseOnly
                                    ? 'Optional grouping tag for organizing petty cash categories.'
                                    : 'Grouping tag for organizing departmental P&L and Income & Expenditure statements.'),

                            Toggle::make('is_active')
                                ->label('Active in POS & Dropdowns')
                                ->default(true)
                                ->inline(false)
                                ->disabled(fn (?Account $record): bool => $record !== null && $record->is_system)
                                ->helperText('Inactive categories are hidden from the POS Petty Cash dropdown while preserving historical records.'),
                        ]),

                        Textarea::make('description')
                            ->label('Description & Purpose')
                            ->rows(3)
                            ->placeholder('Describe when staff should select this expense category.')
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}

