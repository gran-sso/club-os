<?php

namespace App\Filament\Resources\Inventory;

use App\Domain\Inventory\Models\InventoryCategory;
use App\Domain\Inventory\Models\InventoryItem;
use App\Domain\Inventory\Models\MeasurementUnit;
use App\Domain\Tariff\Models\Department;
use App\Filament\Resources\Inventory\Pages\ListInventoryItems;
use App\Filament\Resources\Inventory\Tables\InventoryItemsTable;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class InventoryItemResource extends Resource
{
    protected static ?string $model = InventoryItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|\UnitEnum|null $navigationGroup = 'Commercial & Billing';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Inventory Items';

    protected static ?string $recordTitleAttribute = 'name';

    protected static int $globalSearchResultsLimit = 6;

    protected static ?int $globalSearchSort = 9;

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'sku', 'barcode', 'category'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return "Item: {$record->name} ({$record->sku})";
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        $stock = (float) ($record->current_stock_qty ?? 0) . ' ' . ($record->base_unit ?? 'units');
        $isLowStock = ($record->reorder_level && $record->current_stock_qty <= $record->reorder_level);

        return [
            'Category' => ucfirst($record->category ?? 'Stock'),
            'Stock on Hand' => $stock,
            'Barcode' => $record->barcode ?? 'N/A',
            'Stock Alert' => $isLowStock ? 'Low Stock Warning' : 'Normal',
        ];
    }

    public static function getGlobalSearchResultUrl(\Illuminate\Database\Eloquent\Model $record): ?string
    {
        return static::getUrl('index');
    }

    public static function canViewAny(): bool
    {
        if (! \App\Domain\Shared\Services\LicenseManager::isActive('inventory')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['stock.view', 'stock.manage']));
    }

    public static function canCreate(): bool
    {
        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('stock.manage'));
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('stock.manage'));
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                \Filament\Schemas\Components\Section::make('Stock Item Master Details')
                    ->description('Register liquor, beer, wine, beverages, and club consumables.')
                    ->columnSpanFull()
                    ->schema([
                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\TextInput::make('sku')
                                ->label('Item Code (SKU)')
                                ->required()
                                ->maxLength(64)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g. LIQ-SIG-750ML or BEV-COKE-330')
                                ->helperText('Unique stock-keeping unit reference.'),

                            \Filament\Forms\Components\TextInput::make('barcode')
                                ->label('Bottle / Packaging Barcode (EAN)')
                                ->maxLength(64)
                                ->placeholder('e.g. 8901234567890')
                                ->helperText('Used for fast receiving and bar stock reconciliation.'),
                        ]),

                        \Filament\Forms\Components\TextInput::make('name')
                            ->label('Item Name / Brand')
                            ->required()
                            ->maxLength(150)
                            ->placeholder('e.g. Signature Rare Aged Whisky 750ml Bottle'),

                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\Select::make('department_code')
                                ->label('Club Department / Store')
                                ->required()
                                ->searchable()
                                ->options(fn (?InventoryItem $record) => Department::optionsMap($record?->department_code))
                                ->default('bar'),

                            \Filament\Forms\Components\Select::make('category')
                                ->label('Item Category')
                                ->required()
                                ->live()
                                ->searchable()
                                ->options(fn (?InventoryItem $record) => InventoryCategory::optionsMap($record?->category))
                                ->default(fn () => array_key_first(InventoryCategory::optionsMap()) ?? 'liquor')
                                ->afterStateUpdated(function (?string $state, callable $set, ?InventoryItem $record): void {
                                    if ($record !== null || ! $state) {
                                        return;
                                    }
                                    $cat = InventoryCategory::where('code', $state)->first();
                                    if ($cat?->department_code) {
                                        $set('department_code', $cat->department_code);
                                    }
                                    if ($cat?->default_unit) {
                                        $set('base_unit', $cat->default_unit);
                                    }
                                })
                                ->createOptionForm([
                                    \Filament\Forms\Components\TextInput::make('name')
                                        ->label('Category Name')
                                        ->required()
                                        ->maxLength(120)
                                        ->placeholder('e.g. Bakery & Confectionery'),
                                    \Filament\Forms\Components\TextInput::make('code')
                                        ->label('Category Code (Slug)')
                                        ->required()
                                        ->maxLength(40)
                                        ->unique(InventoryCategory::class, 'code')
                                        ->dehydrateStateUsing(fn ($state) => strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', (string) $state), '_')))
                                        ->placeholder('e.g. bakery'),
                                    \Filament\Forms\Components\Select::make('department_code')
                                        ->label('Default Department')
                                        ->options(fn () => Department::optionsMap())
                                        ->nullable(),
                                    \Filament\Forms\Components\Toggle::make('is_excise_applicable')
                                        ->label('Subject to Excise / FL-4 Liquor Register')
                                        ->default(false),
                                ])
                                ->createOptionUsing(function (array $data): string {
                                    abort_unless((bool) auth()->user()?->hasAnyClubPermission(['stock.manage', 'tariffs.manage', 'settings.manage']), 403);
                                    $code = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', (string) $data['code']), '_'));
                                    $cat = InventoryCategory::create([
                                        'code' => $code,
                                        'name' => trim((string) $data['name']),
                                        'department_code' => $data['department_code'] ?? null,
                                        'is_excise_applicable' => (bool) ($data['is_excise_applicable'] ?? false),
                                        'sort_order' => ((int) InventoryCategory::max('sort_order')) + 1,
                                        'is_active' => true,
                                    ]);

                                    return $cat->code;
                                })
                                ->createOptionAction(fn (Action $action) => $action
                                    ->label('New Category')
                                    ->modalHeading('Create Inventory Category')
                                    ->visible(fn (): bool => (bool) auth()->user()?->hasAnyClubPermission(['stock.manage', 'tariffs.manage', 'settings.manage']))),
                        ]),

                        \Filament\Schemas\Components\Grid::make(2)
                            ->visible(fn ($get): bool => InventoryCategory::isExciseCode($get('category')))
                            ->schema([
                                \Filament\Forms\Components\Select::make('excise_category')
                                    ->label('Kerala Excise Register Group (FL-4)')
                                    ->options([
                                        'imfl' => 'IMFL (Whisky / Brandy / Rum / Vodka / Gin)',
                                        'foreign_liquor' => 'Foreign Liquor / BIO (Imported)',
                                        'beer' => 'Beer & Breezers',
                                        'wine' => 'Wine & Cider',
                                    ])
                                    ->default('imfl')
                                    ->nullable(),

                                \Filament\Forms\Components\TextInput::make('bottle_size_ml')
                                    ->label('Bottle Capacity (ml)')
                                    ->numeric()
                                    ->minValue(1)
                                    ->default(750)
                                    ->placeholder('e.g. 750, 1000, 650, 330')
                                    ->helperText('Used for Kerala Excise FL-4 reporting (Bottles + Loose ml & Bulk Litres).'),
                            ]),
                    ]),

                \Filament\Schemas\Components\Section::make('Unit of Measure, Costing & Reorder Thresholds')
                    ->description('Liquor stock is tracked in milliliters (ml) and costed on a perpetual moving weighted-average basis.')
                    ->columnSpanFull()
                    ->schema([
                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\Select::make('base_unit')
                                ->label('Base Unit of Measurement')
                                ->required()
                                ->searchable()
                                ->options(fn (?InventoryItem $record) => MeasurementUnit::optionsMap($record?->base_unit))
                                ->default('ml')
                                ->createOptionForm([
                                    \Filament\Forms\Components\TextInput::make('code')
                                        ->label('Unit Code')
                                        ->required()
                                        ->maxLength(24)
                                        ->unique(MeasurementUnit::class, 'code')
                                        ->placeholder('e.g. keg'),
                                    \Filament\Forms\Components\TextInput::make('name')
                                        ->label('Unit Name')
                                        ->required()
                                        ->maxLength(80)
                                        ->placeholder('e.g. Kegs (50L Draft)'),
                                ])
                                ->createOptionUsing(function (array $data): string {
                                    abort_unless((bool) auth()->user()?->hasAnyClubPermission(['stock.manage', 'tariffs.manage', 'settings.manage']), 403);
                                    $code = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', (string) $data['code']), '_'));
                                    $unit = MeasurementUnit::create([
                                        'code' => $code,
                                        'name' => trim((string) $data['name']),
                                        'symbol' => $code,
                                        'sort_order' => ((int) MeasurementUnit::max('sort_order')) + 1,
                                        'is_active' => true,
                                    ]);

                                    return $unit->code;
                                })
                                ->helperText('All bar pours (30ml, 60ml) or stock issues deduct from this base unit.'),

                            \Filament\Forms\Components\TextInput::make('reorder_level')
                                ->label('Low Stock Alert Level')
                                ->numeric()
                                ->minValue(0)
                                ->default(1500)
                                ->required()
                                ->helperText('System flags low stock when quantity drops below this threshold (in base units).'),
                        ]),

                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\TextInput::make('current_stock_qty')
                                ->label('Stock Available Now')
                                ->numeric()
                                ->default(0)
                                ->required()
                                ->helperText('Physical quantity on hand in cellar & bar counters.'),

                            \Filament\Forms\Components\TextInput::make('current_avg_cost_paise')
                                ->label('Average Purchase Cost (₹)')
                                ->numeric()
                                ->minValue(0)
                                ->prefix('₹')
                                ->formatStateUsing(fn ($state) => $state !== null ? $state / 100 : 0)
                                ->dehydrateStateUsing(fn ($state) => (int) round(((float) $state) * 100))
                                ->helperText('Weighted average cost per base unit in Rupees. Used for perpetual COGS.'),
                        ]),

                        \Filament\Forms\Components\Toggle::make('is_active')
                            ->label('Active for Purchasing and Serving Issue')
                            ->default(true),
                    ]),

                \Filament\Schemas\Components\Section::make('Linked Menu & Price List Items')
                    ->description('All Counter POS selling prices currently connected to this stock item.')
                    ->columnSpanFull()
                    ->visibleOn('edit')
                    ->headerActions([
                        Action::make('addSellingPrice')
                            ->label('Add Selling Price')
                            ->icon('heroicon-o-plus-circle')
                            ->color('success')
                            ->visible(fn (): bool => (bool) auth()->user()?->hasClubPermission('tariffs.manage'))
                            ->modalHeading(fn (?InventoryItem $record): string => "Add Menu Selling Price for " . ($record?->name ?? 'Stock Item'))
                            ->modalDescription('Creates an active Menu & Price List entry pre-linked to deduct this physical stock item at Counter POS.')
                            ->modalSubmitActionLabel('Create Price & Link Stock')
                            ->form(fn (?InventoryItem $record): array => $record ? InventoryItemsTable::addSellingPriceFormSchema($record) : [])
                            ->action(fn (?InventoryItem $record, array $data, Action $action) => $record ? InventoryItemsTable::executeAddSellingPrice($record, $data, $action) : null),
                    ])
                    ->schema([
                        \Filament\Forms\Components\Placeholder::make('linked_menu_prices')
                            ->hiddenLabel()
                            ->content(fn (?InventoryItem $record) => $record
                                ? view('filament.components.inventory-serving-prices-list', ['item' => $record])
                                : ''),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return InventoryItemsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryItems::route('/'),
        ];
    }
}
