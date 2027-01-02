<?php

namespace App\Filament\Resources\Members\Pages;

use App\Domain\Billing\Models\PaymentReceipt;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\MemberNote;
use App\Domain\Membership\Services\CardService;
use App\Domain\Membership\Services\MemberService;
use App\Domain\Shared\Enums\TenderType;
use App\Filament\Resources\Members\MemberResource;
use Carbon\Carbon;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CreateMember extends CreateRecord
{
    protected static string $resource = MemberResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $personData = [
            'title' => $data['title'] ?? null,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'date_of_birth' => $data['date_of_birth'] ?? null,
            'gender' => $data['gender'] ?? null,
            'blood_group' => $data['blood_group'] ?? null,
            'profession' => $data['profession'] ?? null,
            'designation' => $data['designation'] ?? null,
            'organization' => $data['organization'] ?? null,
            'address_line1' => $data['address_line1'] ?? null,
            'address_line2' => $data['address_line2'] ?? null,
            'city' => $data['city'] ?? null,
            'state' => $data['state'] ?? 'Kerala',
            'postal_code' => $data['postal_code'] ?? null,
            'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
            'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
            'id_proof_type' => $data['id_proof_type'] ?? null,
            'id_proof_number' => $data['id_proof_number'] ?? null,
            'id_proof_path' => $data['id_proof_path'] ?? null,
            'application_form_path' => $data['application_form_path'] ?? null,
            'photo_path' => $data['photo_path'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];

        $memberAttributes = [
            'proposer_member_id' => ! empty($data['proposer_member_id']) ? (int) $data['proposer_member_id'] : null,
            'seconder_member_id' => ! empty($data['seconder_member_id']) ? (int) $data['seconder_member_id'] : null,
            'wedding_anniversary' => $data['wedding_anniversary'] ?? null,
            'vehicle_numbers' => $data['vehicle_numbers'] ?? null,
            'committee_role' => $data['committee_role'] ?? null,
        ];

        $member = app(MemberService::class)->registerMember(
            $personData,
            (int) $data['membership_category_id'],
            $data['membership_number'],
            $data['joined_at'] ?? null,
            $data['valid_until'] ?? null,
            $memberAttributes
        );

        if (!empty($data['status']) && $data['status'] !== 'active') {
            $member->update(['status' => $data['status']]);
        }

        if (!empty($data['rfid_card_number'])) {
            app(CardService::class)->issueCard(
                $member,
                $data['rfid_card_number'],
                'Initial card issuance on member registration'
            );
        }

        if (!empty($data['collect_initial_fee']) && empty($data['historical_fees_already_paid'])) {
            $category = $member->category;
            $admissionPaidRupees = (float) ($data['admission_fee_amount_rupees'] ?? 0);
            $admissionPaidPaise = (int) round($admissionPaidRupees * 100);
            $targetAdmissionPaise = max((int) ($category?->admission_fee_paise ?? 0), $admissionPaidPaise);
            $annualFeeRupees = (float) ($data['annual_fee_amount_rupees'] ?? $data['initial_fee_amount_rupees'] ?? 0);
            $annualFeePaise = (int) round($annualFeeRupees * 100);
            $admissionDueDate = ! empty($data['admission_fee_due_date']) ? Carbon::parse($data['admission_fee_due_date'])->toDateString() : null;

            $joinedDate = $member->joined_at ?? now();
            $validUntil = !empty($data['valid_until'])
                ? $data['valid_until']
                : MemberService::resolveAnnualValidUntilDate(Carbon::parse($joinedDate), 1);

            $tender = match ($data['fee_tender_type'] ?? 'cash') {
                'digital' => TenderType::DIGITAL,
                'bank_transfer' => TenderType::BANK_TRANSFER,
                'cheque' => TenderType::CHEQUE,
                default => TenderType::CASH,
            };

            $totalCombinedPaise = $admissionPaidPaise + $annualFeePaise;
            $combinedReceipt = null;
            $receiptNumber = null;

            if ($totalCombinedPaise > 0) {
                $yearMonth = now()->format('Ym');
                $receiptCount = PaymentReceipt::where('receipt_number', 'LIKE', "RCP-{$yearMonth}-%")->count() + 1;
                $receiptNumber = sprintf("RCP-%s-%05d", $yearMonth, $receiptCount);

                $combinedReceipt = PaymentReceipt::create([
                    'receipt_number' => $receiptNumber,
                    'shift_id' => null,
                    'bill_id' => null,
                    'wallet_transaction_id' => null,
                    'customer_type' => Member::class,
                    'customer_id' => $member->id,
                    'tender_type' => $tender,
                    'amount_paise' => $totalCombinedPaise,
                    'provider_name' => 'secretariat_manual',
                    'provider_reference' => $data['fee_reference'] ?? "MEM-REG-{$member->membership_number}",
                    'provider_status' => 'confirmed',
                    'idempotency_key' => (string) Str::uuid(),
                    'confirmed_at' => now(),
                    'created_by_user_id' => auth()->id(),
                ]);
            }

            if ($admissionPaidPaise > 0) {
                app(MemberService::class)->recordAdmissionInstallment(
                    member: $member,
                    amountPaise: $admissionPaidPaise,
                    tender: $tender,
                    reference: $data['fee_reference'] ?? null,
                    actor: auth()->user(),
                    dueDate: $admissionDueDate,
                    notes: 'Initial admission fee payment upon registration',
                    targetFeePaise: $targetAdmissionPaise,
                    existingReceipt: $combinedReceipt
                );
            } else {
                $member->update([
                    'admission_fee_status' => $targetAdmissionPaise === 0 ? 'waived' : 'pending',
                    'admission_fee_paise' => $targetAdmissionPaise,
                    'admission_fee_paid_paise' => 0,
                    'admission_fee_due_date' => $targetAdmissionPaise > 0 ? $admissionDueDate : null,
                ]);
            }

            $member->update([
                'fee_status' => ($annualFeePaise > 0 || ($category && (int) $category->annual_fee_paise === 0)) ? 'paid' : 'pending',
                'last_fee_paid_at' => ($annualFeePaise > 0 || ($category && (int) $category->annual_fee_paise === 0)) ? now() : null,
                'last_fee_receipt_number' => $receiptNumber,
                'valid_until' => $validUntil,
            ]);
        } elseif (!empty($data['historical_fees_already_paid'])) {
            $category = $member->category;
            $admissionPaise = (int) ($category?->admission_fee_paise ?? 0);
            $admissionStatus = $admissionPaise === 0 ? 'waived' : 'paid';
            $paidAt = !empty($data['historical_fee_paid_at'])
                ? Carbon::parse($data['historical_fee_paid_at'])
                : ($member->joined_at ?? now());
            $historicalRef = trim((string) ($data['historical_receipt_ref'] ?? '')) ?: null;

            $isExpired = ($data['status'] ?? 'active') === 'expired'
                || ($member->valid_until !== null && $member->valid_until->endOfDay()->lt(now()->startOfDay()));
            $annualStatus = $isExpired ? 'pending' : 'paid';

            $validUntil = $member->valid_until;
            if ($validUntil === null && $category && (int) $category->annual_fee_paise > 0 && $annualStatus === 'paid') {
                $validUntil = MemberService::defaultAnnualValidUntilDate();
            }

            $member->update([
                'admission_fee_status' => $admissionStatus,
                'admission_fee_paise' => $admissionPaise,
                'admission_fee_paid_paise' => $admissionStatus === 'paid' ? $admissionPaise : 0,
                'admission_fee_paid_at' => $admissionStatus === 'paid' ? $paidAt : null,
                'admission_fee_receipt_number' => $admissionStatus === 'paid' ? $historicalRef : null,
                'fee_status' => $annualStatus,
                'last_fee_paid_at' => $annualStatus === 'paid' ? $paidAt : null,
                'last_fee_receipt_number' => $annualStatus === 'paid' ? $historicalRef : null,
                'valid_until' => $validUntil,
            ]);

            $refLabel = $historicalRef ? " (Historical Ref: {$historicalRef})" : '';
            MemberNote::create([
                'member_id' => $member->id,
                'created_by_user_id' => auth()->id(),
                'category' => 'general',
                'note' => "Existing club member onboarded with historical fees marked as already paid{$refLabel}. Admission Fee: " . ucfirst($admissionStatus) . "; Annual Dues: " . ucfirst($annualStatus) . '. Zero counter receipt generated.',
            ]);
        } else {
            $category = $member->category;
            $member->update([
                'admission_fee_status' => ($category && $category->admission_fee_paise == 0) ? 'waived' : 'pending',
                'admission_fee_paise' => $category?->admission_fee_paise ?? 0,
                'admission_fee_paid_paise' => 0,
                'fee_status' => 'pending',
            ]);
        }

        app(\App\Domain\Shared\Services\AuditLogService::class)->logMemberChange(
            member: $member,
            action: 'admitted',
            new: ['membership_number' => $member->membership_number, 'status' => (string) ($member->status?->value ?? $member->status)]
        );

        return $member;
    }
}
