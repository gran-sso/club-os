<?php

namespace App\Filament\Resources\InventoryCategories;

use App\Domain\Inventory\Models\InventoryCategory;
use App\Domain\Inventory\Models\InventoryItem;
use App\Domain\Inventory\Models\MeasurementUnit;
use App\Domain\Shared\Services\LicenseManager;
use App\Domain\Tariff\Models\Department;
use App\Filament\Resources\InventoryCategories\Pages\ListInventoryCategories;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class InventoryCategoryResource extends Resource
{
    protected static ?string $model = InventoryCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|\UnitEnum|null $navigationGroup = 'Club Master Setup';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Inventory Categories';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        if (! LicenseManager::isActive('pos_counter') && ! LicenseManager::isActive('inventory_bar')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['stock.view', 'stock.manage', 'tariffs.manage', 'settings.manage']));
    }

    public static function canCreate(): bool
    {
        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['stock.manage', 'tariffs.manage', 'settings.manage']));
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return static::canCreate();
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if (! static::canCreate()) {
            return false;
        }

        return ! InventoryItem::where('category', $record->code)->exists();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Inventory Category Configuration')
                    ->description('Define stock item classifications tailored to your club (e.g., Spirits, Bakery, Linen, Shuttlecocks).')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('code')
                                ->label('Category Code')
                                ->required()
                                ->maxLength(40)
                                ->unique(ignoreRecord: true)
                                ->disabled(fn (?InventoryCategory $record) => $record !== null && InventoryItem::where('category', $record->code)->exists())
                                ->dehydrated()
                                ->dehydrateStateUsing(fn ($state) => strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', (string) $state), '_')))
                                ->placeholder('e.g. bar_mixers, bakery_raw, sports_shuttle')
                                ->helperText('Unique lowercase slug. Locked once inventory items reference it.'),

                            TextInput::make('name')
                                ->label('Display Name')
                                ->required()
                                ->maxLength(120)
                                ->placeholder('e.g. IMFL / Spirits or Sports Court Consumables'),
                        ]),

                        Grid::make(3)->schema([
                            Select::make('department_code')
                                ->label('Default Department')
                                ->options(fn (?InventoryCategory $record) => Department::optionsMap($record?->department_code))
                                ->searchable()
                                ->nullable()
                                ->helperText('Suggested department when creating new items in this category.'),

                            Select::make('default_unit')
                                ->label('Default Unit of Measure')
                                ->options(fn (?InventoryCategory $record) => MeasurementUnit::optionsMap($record?->default_unit))
                                ->searchable()
                                ->nullable()
                                ->helperText('Suggested stock unit (e.g. ml, bottle, pcs, kg).'),

                            TextInput::make('sort_order')
                                ->label('Display Order')
                                ->numeric()
                                ->default(10)
                                ->required(),
                        ]),

                        Grid::make(2)->schema([
                            Toggle::make('is_excise_applicable')
                                ->label('Subject to Kerala Excise / FL-4 Liquor Register')
                                ->default(false)
                                ->helperText('Enable for Spirits, Beer, Wine, and Foreign Liquor categories to show bottle capacity and FL-4 fields.'),

                            Toggle::make('is_active')
                                ->label('Active for New Inventory Items')
                                ->default(true)
                                ->helperText('Disable to hide from new item dropdowns while keeping historical reports intact.'),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('sort_order')
                    ->label('#')
                    ->sortable()
                    ->width('60px'),

                TextColumn::make('code')
                    ->label('Code')
                    ->badge()
                    ->color('gray')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Category Name')
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('department_code')
                    ->label('Default Dept')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state ? (Department::optionsMap($state)[$state] ?? $state) : '—')
                    ->color('info'),

                TextColumn::make('default_unit')
                    ->label('Default Unit')
                    ->badge()
                    ->color('gray')
                    ->placeholder('—'),

                IconColumn::make('is_excise_applicable')
                    ->label('Excise FL-4')
                    ->boolean(),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_excise_applicable')
                    ->label('Excise Applicable'),
                TernaryFilter::make('is_active')
                    ->label('Active Status'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (InventoryCategory $record): bool => static::canDelete($record)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryCategories::route('/'),
        ];
    }
}
