<?php

namespace App\Filament\Resources\CourtBookings\Pages;

use App\Domain\Billing\Models\Shift;
use App\Domain\Facility\Services\CourtBookingService;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Tariff\Models\Facility;
use App\Filament\Resources\CourtBookings\CourtBookingResource;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateCourtBooking extends CreateRecord
{
    protected static string $resource = CourtBookingResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $court = Facility::findOrFail((int) $data['facility_id']);
        $member = Member::findOrFail((int) $data['member_id']);
        $startTime = $data['start_time'];
        $endTime = Carbon::parse($startTime)->addHour()->toTimeString();

        $slotStart = Carbon::parse("{$data['booking_date']} {$startTime}");
        if ($slotStart->isPast()) {
            throw new \InvalidArgumentException("Cannot book a badminton court slot for a past time ({$slotStart->format('d M Y, g:i A')}).");
        }

        $tenderType = TenderType::tryFrom((string) ($data['tender_type'] ?? TenderType::PREPAID->value)) ?? TenderType::PREPAID;
        $shift = $tenderType === TenderType::PREPAID
            ? null
            : Shift::where('status', 'open')->latest('id')->first();

        try {
            return app(CourtBookingService::class)->bookAndSettleCourt(
                court: $court,
                member: $member,
                bookingDate: $data['booking_date'],
                startTime: $startTime,
                endTime: $endTime,
                tenderType: $tenderType,
                shift: $shift,
                user: auth()->user(),
                notes: $data['notes'] ?? null,
            );
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Upfront Court Settlement Required')
                ->body($e->getMessage())
                ->danger()
                ->send();

            throw new Halt();
        }
    }
}

