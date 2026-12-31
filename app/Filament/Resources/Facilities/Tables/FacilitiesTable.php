<?php

namespace App\Filament\Resources\Facilities\Tables;

use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class FacilitiesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->weight('bold'),
                TextColumn::make('name')
                    ->label('Facility Name')
                    ->searchable(),
                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'swimming_pool' => 'Swimming Pool',
                        'hall' => 'Hall / Venue',
                        'card_room' => 'Card Room',
                        default => ucfirst((string) $state),
                    })
                    ->color(fn ($state) => match ($state) {
                        'room' => 'info',
                        'hall' => 'warning',
                        'court', 'swimming_pool' => 'success',
                        default => 'primary',
                    }),
                TextColumn::make('billing_mode')
                    ->label('Billing Mode')
                    ->badge()
                    ->state(fn ($record): string => $record->billingModeLabel())
                    ->color(fn ($record) => match ($record->billing_mode) {
                        'wallet_pay_per_use' => 'warning',
                        'subscription_only' => 'info',
                        'hybrid' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('tier_tariffs')
                    ->label('Tariffs (Mem / Aff / Guest)')
                    ->state(function ($record): string {
                        $m = $record->defaultTariff?->rate_paise;
                        $a = $record->affiliatedTariff?->rate_paise;
                        $g = $record->guestTariff?->rate_paise;

                        if ($m === null && $a === null && $g === null) {
                            return '—';
                        }

                        $fmt = fn (?int $p): string => $p !== null ? '₹' . number_format($p / 100, 0) : '—';

                        return "{$fmt($m)} / {$fmt($a)} / {$fmt($g)}";
                    })
                    ->toggleable(),
                TextColumn::make('capacity')
                    ->label('Capacity')
                    ->numeric(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('housekeeping_status')
                    ->label('Room Status')
                    ->badge()
                    ->state(fn ($record): string => $record->type === 'room' ? ucfirst($record->housekeeping_status ?? 'clean') : '—')
                    ->color(fn ($record, string $state): string => match (true) {
                        $record->type !== 'room' => 'gray',
                        strtolower($state) === 'dirty' => 'warning',
                        default => 'success',
                    }),
            ])
            ->filters([
                \Filament\Tables\Filters\SelectFilter::make('type')
                    ->options([
                        'room' => 'Accommodation Rooms',
                        'hall' => 'Halls & Event Venues',
                        'court' => 'Sports Courts',
                        'swimming_pool' => 'Swimming Pools',
                        'gym' => 'Gymnasium',
                        'bar' => 'Bar & Lounge',
                        'card_room' => 'Card Room',
                        'general' => 'General Infrastructure',
                    ]),
                \Filament\Tables\Filters\SelectFilter::make('billing_mode')
                    ->label('Billing Mode')
                    ->options(\App\Domain\Tariff\Models\Facility::billingModeOptions()),
            ])
            ->recordActions([
                \Filament\Actions\EditAction::make()
                    ->after(function ($record): void {
                        if ($record->type === 'room' && $record->wasChanged('housekeeping_status')) {
                            $status = in_array($record->housekeeping_status, ['clean', 'dirty'], true)
                                ? $record->housekeeping_status
                                : 'clean';

                            app(\App\Domain\Facility\Services\RoomReservationService::class)
                                ->updateRoomOperationalStatus(
                                    facilityId: $record->id,
                                    targetStatus: $status,
                                    dateStr: now()->toDateString(),
                                    user: auth()->user(),
                                );
                        }
                    }),
            ]);
    }
}
