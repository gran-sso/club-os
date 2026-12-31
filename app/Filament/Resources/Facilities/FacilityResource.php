<?php

namespace App\Filament\Resources\Facilities;

use App\Domain\Tariff\Models\Facility;
use App\Filament\Resources\Facilities\Pages\ListFacilities;
use App\Filament\Resources\Facilities\Tables\FacilitiesTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class FacilityResource extends Resource
{
    protected static ?string $model = Facility::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|\UnitEnum|null $navigationGroup = 'Club Master Setup';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Facilities Master';

    protected static ?string $recordTitleAttribute = 'name';

    protected static int $globalSearchResultsLimit = 5;

    protected static ?int $globalSearchSort = 18;

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'code', 'type'];
    }

    public static function getGlobalSearchResultTitle(\Illuminate\Database\Eloquent\Model $record): string
    {
        return "Facility: {$record->name} ({$record->code})";
    }

    public static function getGlobalSearchResultDetails(\Illuminate\Database\Eloquent\Model $record): array
    {
        return [
            'Type' => ucfirst($record->type ?? 'facility'),
            'Capacity' => $record->capacity ? $record->capacity . ' persons' : 'N/A',
            'Status' => $record->is_active ? 'Active' : 'Inactive',
        ];
    }

    public static function getGlobalSearchResultUrl(\Illuminate\Database\Eloquent\Model $record): ?string
    {
        return static::getUrl('index');
    }

    public static function canViewAny(): bool
    {
        if (! \App\Domain\Shared\Services\LicenseManager::isActive('lodging')
            && ! \App\Domain\Shared\Services\LicenseManager::isActive('sports')
            && ! \App\Domain\Shared\Services\LicenseManager::isActive('pos_counter')) {
            return false;
        }

        $user = auth()->user();

        return (bool) ($user && $user->hasAnyClubPermission(['facilities.view', 'facilities.manage']));
    }

    public static function canCreate(): bool
    {
        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('facilities.manage'));
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        $user = auth()->user();

        return (bool) ($user && $user->hasClubPermission('facilities.manage'));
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
                \Filament\Schemas\Components\Section::make('Club Facility Details')
                    ->description('Configure accommodation rooms, sports courts, swimming pools, gymnasiums, and event halls.')
                    ->columnSpanFull()
                    ->schema([
                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\TextInput::make('code')
                                ->label('Facility Identifier Code')
                                ->required()
                                ->maxLength(32)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g. ROOM-101, COURT-1, POOL-1, HALL-MAIN')
                                ->helperText('Unique reference identifier for booking, gate terminals, and maintenance logs.'),

                            \Filament\Forms\Components\TextInput::make('name')
                                ->label('Facility Display Name')
                                ->required()
                                ->maxLength(100)
                                ->placeholder('e.g. Main Swimming Pool, Banquet Hall, or Indoor Court 1'),
                        ]),

                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\Select::make('type')
                                ->label('Facility Classification')
                                ->required()
                                ->live()
                                ->options([
                                    'room' => 'Accommodation Room (Nightly Stays)',
                                    'hall' => 'Hall / Event Venue (Birthdays, Weddings, Functions)',
                                    'court' => 'Badminton Court (Hourly Slots)',
                                    'swimming_pool' => 'Swimming Pool (Main / Kids / Heated Pool)',
                                    'gym' => 'Gymnasium (Plans & Daily / Wallet Access)',
                                    'bar' => 'Bar & Lounge (Counter & Seating)',
                                    'card_room' => 'Card Room (Table Usage)',
                                    'general' => 'General Clubhouse Infrastructure',
                                ])
                                ->default('room')
                                ->afterStateUpdated(function ($state, callable $set): void {
                                    $defaultMode = match ($state) {
                                        'room', 'hall' => Facility::BILLING_WALLET_PAY_PER_USE,
                                        'court', 'gym', 'swimming_pool' => Facility::BILLING_HYBRID,
                                        default => Facility::BILLING_FREE_WITH_MEMBERSHIP,
                                    };
                                    $set('billing_mode', $defaultMode);
                                })
                                ->helperText('Determines availability rules, booking intervals, and capacity checks.'),

                            \Filament\Forms\Components\TextInput::make('capacity')
                                ->label('Maximum Guest / Swimmer / Player Capacity')
                                ->numeric()
                                ->minValue(1)
                                ->default(2)
                                ->required()
                                ->helperText('Max simultaneous occupants (e.g. 2 for room, 4 for court, 30 for pool, 250 for hall).'),
                        ]),

                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\Select::make('billing_mode')
                                ->label('Member Billing & Access Mode')
                                ->required()
                                ->options(Facility::billingModeOptions())
                                ->default(Facility::BILLING_HYBRID)
                                ->live()
                                ->helperText('Choose whether this facility uses Subscriptions, Prepaid Wallet Pay-Per-Use, or Hybrid.'),

                            \Filament\Forms\Components\Toggle::make('is_active')
                                ->label('Operational & Available for Bookings')
                                ->default(true)
                                ->helperText('When disabled, this facility is removed from reservation schedules and front-desk booking.'),
                        ]),

                        \Filament\Schemas\Components\Grid::make(3)->schema([
                            \Filament\Forms\Components\Select::make('default_tariff_id')
                                ->label('Club Member Tariff (Default)')
                                ->options(fn () => \App\Domain\Tariff\Models\Tariff::where('is_active', true)
                                    ->orderBy('name')
                                    ->get()
                                    ->mapWithKeys(fn ($t) => [$t->id => "{$t->name} (₹" . number_format($t->rate_paise / 100, 2) . ")"]))
                                ->searchable()
                                ->preload()
                                ->nullable()
                                ->helperText('Standard rate applied to Club Members (and fallback if guest/affiliated rates are blank).'),

                            \Filament\Forms\Components\Select::make('affiliated_tariff_id')
                                ->label('Affiliated Member Tariff (Optional)')
                                ->options(fn () => \App\Domain\Tariff\Models\Tariff::where('is_active', true)
                                    ->orderBy('name')
                                    ->get()
                                    ->mapWithKeys(fn ($t) => [$t->id => "{$t->name} (₹" . number_format($t->rate_paise / 100, 2) . ")"]))
                                ->searchable()
                                ->preload()
                                ->nullable()
                                ->helperText('Rate for visiting Affiliated Club Members (falls back to Guest / Member tariff if blank).'),

                            \Filament\Forms\Components\Select::make('guest_tariff_id')
                                ->label('Sponsored Guest Tariff (Optional)')
                                ->options(fn () => \App\Domain\Tariff\Models\Tariff::where('is_active', true)
                                    ->orderBy('name')
                                    ->get()
                                    ->mapWithKeys(fn ($t) => [$t->id => "{$t->name} (₹" . number_format($t->rate_paise / 100, 2) . ")"]))
                                ->searchable()
                                ->preload()
                                ->nullable()
                                ->helperText('Non-member / Sponsored Guest rate (falls back to Member tariff if blank).'),
                        ]),

                        \Filament\Schemas\Components\Grid::make(2)->schema([
                            \Filament\Forms\Components\Select::make('housekeeping_status')
                                ->label('Room Cleaning Status')
                                ->options([
                                    'clean' => 'Clean & Ready',
                                    'dirty' => 'Needs Cleaning (Dirty)',
                                ])
                                ->default('clean')
                                ->required(fn ($get): bool => $get('type') === 'room')
                                ->visible(fn ($get): bool => $get('type') === 'room')
                                ->helperText('Live room cleaning status shown on Guest Rooms (101–105) & Dashboard.'),
                        ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return FacilitiesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFacilities::route('/'),
        ];
    }
}
