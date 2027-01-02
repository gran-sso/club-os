<?php

namespace App\Filament\Resources\JournalHeaders\Tables;

use App\Domain\Finance\Services\AccountingDaybookService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class JournalHeadersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('journal_number')
                    ->label('Journal #')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('business_date')
                    ->label('Date')
                    ->date('d M Y')
                    ->sortable(),

                TextColumn::make('source_type')
                    ->label('Source')
                    ->badge()
                    ->color(fn ($state) => match ($state) {
                        'recharge' => 'success',
                        'bill' => 'info',
                        'refund' => 'warning',
                        'contractor_settlement' => 'primary',
                        'inventory_receipt' => 'info',
                        'expense' => 'danger',
                        'opening_balance' => 'primary',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn ($state) => ucfirst(str_replace('_', ' ', $state))),

                TextColumn::make('description')
                    ->label('Description')
                    ->searchable()
                    ->limit(35),

                TextColumn::make('total_debits')
                    ->label('Voucher Amount')
                    ->state(fn ($record) => '₹' . number_format($record->totalDebits() / 100, 2))
                    ->weight('bold')
                    ->color('primary'),

                IconColumn::make('is_balanced')
                    ->label('Balanced')
                    ->state(fn ($record) => $record->isBalanced())
                    ->boolean(),

                TextColumn::make('creator.name')
                    ->label('Posted By')
                    ->searchable()
                    ->default('System Ledger'),

                TextColumn::make('created_at')
                    ->label('Timestamp')
                    ->dateTime('d M H:i'),
            ])
            ->filters([
                SelectFilter::make('source_type')
                    ->searchable()
                    ->options([
                        'recharge' => 'Recharge',
                        'bill' => 'Sales Bill',
                        'refund' => 'Refund',
                        'contractor_settlement' => 'Contractor Settlement',
                        'inventory_receipt' => 'Stock Purchase',
                        'expense' => 'Operating Expense',
                        'opening_balance' => 'Opening Balance Migration',
                        'manual_journal' => 'Manual Journal',
                    ]),
            ])
            ->recordActions([
                Action::make('viewVoucher')
                    ->label('View Voucher')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->color('primary')
                    ->modalHeading(fn ($record) => "Journal Voucher — {$record->journal_number}")
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(function ($record) {
                        $lines = $record->lines()->with('account')->get();
                        return view('filament.components.journal-voucher-modal', [
                            'journal' => $record,
                            'lines' => $lines,
                        ]);
                    }),

                Action::make('reverseJournal')
                    ->label('Reverse')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('danger')
                    ->visible(fn ($record): bool => (bool) (
                        auth()->user()?->hasAnyClubPermission(['journals.reverse', 'journals.manage'])
                        && ! $record->isReversed()
                        && $record->source_type !== 'journal_reversal'
                        && $record->source_type !== 'voucher_reversal'
                    ))
                    ->modalHeading(fn ($record): string => "Reverse Journal {$record->journal_number}")
                    ->modalDescription('Posts a linked contra-sign reversal journal in an open accounting period without modifying immutable history.')
                    ->form([
                        DatePicker::make('reversal_date')
                            ->label('Reversal Posting Date')
                            ->default(now()->toDateString())
                            ->required(),
                        TextInput::make('reason')
                            ->label('Reason for Reversal')
                            ->required()
                            ->maxLength(240),
                    ])
                    ->action(function ($record, array $data, Action $action): void {
                        try {
                            $rev = app(AccountingDaybookService::class)->reverseStandaloneJournal(
                                journal: $record,
                                reason: (string) $data['reason'],
                                reversalDate: (string) $data['reversal_date'],
                                actor: auth()->user(),
                            );
                            Notification::make()
                                ->title('Journal Reversed')
                                ->body("Posted reversal journal {$rev->journal_number}.")
                                ->success()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Reversal Blocked')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                            $action->halt();
                        }
                    }),
            ]);
    }
}
