<?php

namespace App\Filament\Resources\Counters\Schemas;

use App\Domain\Billing\Models\Counter;
use App\Domain\Tariff\Models\Department;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class CounterForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Billing Counter Station Information')
                    ->description('Configure physical POS terminals, billing stations, POS layout mode, and bar tables.')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('code')
                                ->label('Counter Identifier Code')
                                ->required()
                                ->maxLength(32)
                                ->unique(ignoreRecord: true)
                                ->placeholder('e.g. COUNTER-4, BAR-2, or POOL-COUNTER')
                                ->helperText('Unique station code used on shift reconciliation, receipts, and audit logs.'),

                            TextInput::make('name')
                                ->label('Counter Display Name')
                                ->required()
                                ->maxLength(100)
                                ->placeholder('e.g. Poolside Bar Counter or Family Dining POS')
                                ->helperText('Descriptive name shown to cashiers when opening their counter shift.'),
                        ]),

                        Grid::make(2)->schema([
                            Select::make('department_id')
                                ->label('Primary Operating Department')
                                ->options(fn () => Department::where('is_active', true)->pluck('name', 'id'))
                                ->searchable()
                                ->preload()
                                ->nullable()
                                ->helperText('Associates the station with a home department (e.g. Bar & Lounge, Front Desk).'),

                            Select::make('pos_mode')
                                ->label('POS Screen Mode')
                                ->options([
                                    Counter::MODE_STANDARD => 'Standard Linear POS (Reception / General)',
                                    Counter::MODE_BAR_TABLE_GRID => 'Bar Table Grid Mode (Touchscreen Tables + OT)',
                                ])
                                ->default(Counter::MODE_STANDARD)
                                ->required()
                                ->live()
                                ->helperText('Bar Table Grid opens directly onto equal table squares with one-slip OT printing.'),
                        ]),

                        TagsInput::make('table_labels')
                            ->label('Bar / Service Tables')
                            ->placeholder('Type table label (e.g. Table 1, Lawn 2) and press Enter')
                            ->splitKeys(['Tab', ','])
                            ->reorderable()
                            ->visible(fn (Get $get): bool => $get('pos_mode') === Counter::MODE_BAR_TABLE_GRID)
                            ->helperText('Leave blank to default to Table 1 – Table 12 automatically, or enter your exact table names/numbers separated by commas or Enter.'),

                        Toggle::make('is_active')
                            ->label('Active for Shift Operations')
                            ->default(true)
                            ->helperText('When enabled, cashiers can select and open cash shifts at this counter.'),
                    ]),
            ]);
    }
}

