<?php

namespace App\Filament\Resources\ContractorSettlements\Pages;

use App\Domain\Contractor\Models\Contractor;
use App\Domain\Contractor\Services\ContractorSettlementService;
use App\Filament\Resources\ContractorSettlements\ContractorSettlementBatchResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListContractorSettlementBatches extends ListRecords
{
    protected static string $resource = ContractorSettlementBatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateBatch')
                ->label('Generate Daily Settlement Batch')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('primary')
                ->visible(fn (): bool => (bool) auth()->user()?->hasClubPermission('contractor.settle'))
                ->form([
                    Select::make('contractor_id')
                        ->label('Catering Contractor')
                        ->options(fn () => Contractor::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                        ->default(fn () => Contractor::where('is_active', true)->where('department_code', 'food')->orderBy('id')->value('id') ?? Contractor::first()?->id)
                        ->required()
                        ->searchable()
                        ->preload(),
                    DatePicker::make('business_date')
                        ->label('Cutoff Business Date')
                        ->default(now()->subDay()->toDateString())
                        ->required()
                        ->helperText('Paid food sales up to the cutoff time on this date will be batched, excluding GST and deducting club commission per contract terms.'),
                ])
                ->action(function (array $data) {
                    abort_unless((bool) auth()->user()?->hasClubPermission('contractor.settle'), 403);
                    $contractor = ! empty($data['contractor_id'])
                        ? Contractor::find($data['contractor_id'])
                        : Contractor::where('is_active', true)->first();

                    if (! $contractor) {
                        Notification::make()
                            ->title('No Catering Contractor Configured')
                            ->danger()
                            ->send();

                        return;
                    }

                    $service = app(ContractorSettlementService::class);
                    $batch = $service->createSettlementBatch($contractor, $data['business_date'], auth()->id());

                    $commissionNote = ($batch->total_commission_deducted_paise ?? 0) > 0
                        ? ' | Club Margin: ₹' . number_format($batch->total_commission_deducted_paise / 100, 2)
                        : '';

                    Notification::make()
                        ->title("Settlement Batch {$batch->batch_number} Generated")
                        ->body(
                            'Payable: ₹' . number_format($batch->net_payable_paise / 100, 2)
                            . $commissionNote
                            . ' (' . $batch->allocations()->count() . ' food bill lines).'
                        )
                        ->success()
                        ->send();
                }),
        ];
    }
}

