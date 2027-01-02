<?php

namespace Tests\Feature;

use App\Domain\Access\Models\AccessEvent;
use App\Domain\Billing\Models\Bill;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Finance\Models\Account;
use App\Domain\Finance\Models\JournalHeader;
use App\Domain\Finance\Services\UpiQrService;
use App\Domain\Membership\Models\Member;
use App\Domain\Membership\Models\MemberAttachment;
use App\Domain\Membership\Models\MembershipCategory;
use App\Domain\Membership\Services\MemberService;
use App\Domain\Shared\Enums\BillStatus;
use App\Domain\Shared\Enums\MemberStatus;
use App\Domain\Shared\Enums\TenderType;
use App\Domain\Shared\Models\SystemSetting;
use App\Domain\Tariff\Models\Facility;
use App\Domain\Tariff\Models\Tariff;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Livewire\CounterPos;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class PhaseARegencyQuickWinsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $cashier;
    protected User $reception;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('email', 'admin@malabarclub.local')->firstOrFail();
        $this->cashier = User::where('email', 'cashier1@malabarclub.local')->firstOrFail();
        $this->reception = User::where('email', 'reception@malabarclub.local')->firstOrFail();
    }

    public function test_dynamic_upi_qr_renders_amount_locked_svg_and_prints_on_pos_slips(): void
    {
        SystemSetting::set('club_name', 'Regency Club Thrissur', 'identity');
        SystemSetting::set('club_upi_id', 'regencyclub@sbi', 'identity');
        SystemSetting::set('print_upi_qr_on_receipts', '1', 'identity');

        $qr = app(UpiQrService::class)->renderQrPayload(35400, 'Table 4 MC-001', 148);
        $this->assertNotNull($qr);
        $this->assertSame('regencyclub@sbi', $qr['upi_id']);
        $this->assertSame(354.0, $qr['amount_rupees']);
        $this->assertStringContainsString('upi://pay?pa=regencyclub%40sbi', $qr['upi_uri']);
        $this->assertStringContainsString('am=354.00', $qr['upi_uri']);
        $this->assertStringContainsString('<svg data-upi-qr-svg="1"', $qr['svg']);

        // Open bar counter shift and test POS Table Check + Standalone UPI QR Slip
        $counter = Counter::where('code', 'COUNTER-2')->firstOrFail();
        app(ShiftService::class)->openShift($counter->id, $this->cashier->id, 100000);

        $member = Member::where('membership_number', 'MC-001')->firstOrFail();
        $tariff = Tariff::firstOrFail();

        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->call('selectCustomerById', $member->id)
            ->call('addToCart', $tariff->id)
            ->call('printCurrentCartTableCheck')
            ->assertSet('showReceiptModal', true)
            ->assertSet('isTableCheckReceipt', true)
            ->assertSeeHtml('data-upi-qr-svg="1"')
            ->assertSee('UPI ID: regencyclub@sbi')
            ->call('openStandaloneUpiQrSlip')
            ->assertSet('showReceiptModal', true)
            ->assertSet('isUpiQrSlip', true)
            ->assertSeeHtml('data-upi-qr-svg="1"');
    }

    public function test_member_multi_file_attachments_upload_private_stream_rbac_and_idor_guard(): void
    {
        Storage::fake('local');

        $memberA = Member::where('membership_number', 'MC-001')->firstOrFail();
        $memberB = Member::where('membership_number', 'MC-002')->firstOrFail();

        $file = UploadedFile::fake()->create('corporate_noc.pdf', 120, 'application/pdf');

        Livewire::actingAs($this->admin)
            ->test(ViewMember::class, ['record' => $memberA->getRouteKey()])
            ->call('openAttachmentModal')
            ->assertSet('showAttachmentModal', true)
            ->set('attachmentTitle', 'Company Authorization NOC')
            ->set('attachmentCategory', 'corporate')
            ->set('attachmentFile', $file)
            ->set('attachmentNotes', 'Approved by secretary')
            ->call('saveAttachment')
            ->assertHasNoErrors()
            ->assertSet('showAttachmentModal', false);

        $attachment = MemberAttachment::where('member_id', $memberA->id)->firstOrFail();
        $this->assertSame('Company Authorization NOC', $attachment->title);
        $this->assertTrue(Storage::disk('local')->exists($attachment->file_path));

        // Reception (has members.kyc_view) can download private file with no-store headers
        $url = route('members.attachments.show', ['member' => $memberA->id, 'attachment' => $attachment->id]);
        $okResp = $this->actingAs($this->reception)->get($url);
        $okResp->assertOk();
        $this->assertStringContainsString('no-store', (string) $okResp->headers->get('Cache-Control'));

        // Cashier lacks members.kyc_view -> 403 Forbidden
        $this->actingAs($this->cashier)->get($url)->assertForbidden();

        // Cross-member IDOR check -> 404
        $idorUrl = route('members.attachments.show', ['member' => $memberB->id, 'attachment' => $attachment->id]);
        $this->actingAs($this->admin)->get($idorUrl)->assertNotFound();

        // Admin deletes attachment and file is removed from private disk
        $pathBefore = $attachment->file_path;
        Livewire::actingAs($this->admin)
            ->test(ViewMember::class, ['record' => $memberA->getRouteKey()])
            ->call('deleteAttachment', $attachment->id);

        $this->assertDatabaseMissing('member_attachments', ['id' => $attachment->id]);
        $this->assertFalse(Storage::disk('local')->exists($pathBefore));
    }

    public function test_prolonged_inactive_dormant_members_detection_and_directory_filter(): void
    {
        $category = MembershipCategory::where('code', 'ORD')->firstOrFail();
        $memberService = app(MemberService::class);

        $dormantMember = $memberService->registerMember(
            personData: ['first_name' => 'Dormant', 'last_name' => 'Rao', 'phone' => '9895991001'],
            categoryId: $category->id,
            membershipNumber: 'MC-DORM-01',
            joinedAt: now()->subDays(400)->toDateString()
        );
        $dormantMember->update(['last_login_at' => null]);

        $activeMember = $memberService->registerMember(
            personData: ['first_name' => 'Active', 'last_name' => 'Menon', 'phone' => '9895991002'],
            categoryId: $category->id,
            membershipNumber: 'MC-ACTV-01',
            joinedAt: now()->subDays(400)->toDateString()
        );

        // Give Active Member a recent granted AccessEvent 5 days ago
        $facility = Facility::firstOrFail();
        AccessEvent::create([
            'person_id' => $activeMember->person_id,
            'facility_id' => $facility->id,
            'card_number' => 'CARD-ACTV-01',
            'facility_code' => $facility->code,
            'event_type' => 'granted',
            'reason' => 'Gym entry',
            'recorded_at' => now()->subDays(5),
        ]);

        // Give MC-001 a recent Bill 2 days ago
        $mc1 = Member::where('membership_number', 'MC-001')->firstOrFail();
        Bill::create([
            'bill_number' => 'BILL-DORM-TEST-1',
            'customer_type' => Member::class,
            'customer_id' => $mc1->id,
            'department_code' => 'bar',
            'status' => BillStatus::PAID,
            'gross_amount_paise' => 10000,
            'discount_amount_paise' => 0,
            'tax_amount_paise' => 0,
            'net_amount_paise' => 10000,
            'paid_amount_paise' => 10000,
            'idempotency_key' => 'BILL-DORM-TEST-1',
            'idempotency_hash' => hash('sha256', 'BILL-DORM-TEST-1'),
            'created_by_user_id' => $this->admin->id,
            'created_at' => now()->subDays(2),
        ]);

        $dormant180 = $memberService->dormantMemberIds(180);
        $this->assertContains($dormantMember->id, $dormant180);
        $this->assertNotContains($activeMember->id, $dormant180);
        $this->assertNotContains($mc1->id, $dormant180);

        $cardsComp = Livewire::actingAs($this->admin)
            ->test(ListMembers::class)
            ->set('viewMode', 'cards')
            ->set('cardGovernanceFilter', 'dormant_180')
            ->assertSee('MC-DORM-01');

        $cardNumbers = collect($cardsComp->instance()->getCardMembersProperty()->items())
            ->pluck('membership_number')
            ->all();
        $this->assertContains('MC-DORM-01', $cardNumbers);
        $this->assertNotContains('MC-ACTV-01', $cardNumbers);

        Livewire::actingAs($this->admin)
            ->test(ListMembers::class)
            ->filterTable('dormancy', '180')
            ->assertCanSeeTableRecords([$dormantMember])
            ->assertCanNotSeeTableRecords([$activeMember, $mc1]);
    }

    public function test_partial_admission_installments_overdue_balance_and_voting_eligibility(): void
    {
        $category = MembershipCategory::where('code', 'ORD')->firstOrFail(); // admission ₹50,000, annual ₹12,000, voting true
        $memberService = app(MemberService::class);

        $member = $memberService->registerMember(
            personData: ['first_name' => 'Installment', 'last_name' => 'Kumar', 'phone' => '9895992001'],
            categoryId: $category->id,
            membershipNumber: 'MC-INST-01',
            joinedAt: now()->subDays(45)->toDateString(),
            validUntil: now()->addYear()->toDateString(),
            memberAttributes: [
                'status' => MemberStatus::ACTIVE,
                'fee_status' => 'paid',
                'admission_fee_status' => 'pending',
                'admission_fee_paise' => 5000000, // ₹50,000
                'admission_fee_paid_paise' => 0,
                'admission_fee_due_date' => now()->subDays(10)->toDateString(),
            ]
        );

        // Step 1: Collect ₹15,000 partial admission installment
        $inst1 = $memberService->recordAdmissionInstallment(
            member: $member,
            amountPaise: 1500000,
            tender: TenderType::CASH,
            reference: 'CASH-PART-1',
            actor: $this->admin,
            notes: 'First installment on admission'
        );

        $member->refresh();
        $this->assertSame('partial', $member->admission_fee_status);
        $this->assertSame(1500000, $member->admission_fee_paid_amount_paise);
        $this->assertSame(3500000, $member->admission_fee_balance_paise);
        $this->assertTrue($member->isAdmissionFeeOverdue());
        $this->assertFalse($member->hasPaidAdmissionFee());

        $votingBefore = $member->isEligibleToVote();
        $this->assertFalse($votingBefore['eligible']);
        $this->assertStringContainsString('35,000.00', $votingBefore['reasons'][0]);

        // Verify balanced GL journal (1010 Cash -> 3010 Club Capital)
        $jnl1 = JournalHeader::where('source_type', 'admission_installment')
            ->where('source_id', $inst1->id)
            ->firstOrFail();
        $this->assertTrue($jnl1->isBalanced());
        $this->assertSame(1500000, $jnl1->totalDebits());

        // Overpayment guard (₹40,000 > ₹35,000 remaining)
        try {
            $memberService->recordAdmissionInstallment($member, 4000000, TenderType::CASH, null, $this->admin);
            $this->fail('Expected overpayment beyond remaining admission balance to be rejected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('exceeds remaining admission fee balance', $e->getMessage());
        }

        // Directory table & card governance filters find MC-INST-01 under admission_overdue and voting_blocked
        $overdueCards = Livewire::actingAs($this->admin)
            ->test(ListMembers::class)
            ->set('viewMode', 'cards')
            ->set('cardGovernanceFilter', 'admission_overdue');
        $this->assertContains(
            'MC-INST-01',
            collect($overdueCards->instance()->getCardMembersProperty()->items())->pluck('membership_number')->all()
        );

        Livewire::actingAs($this->admin)
            ->test(ListMembers::class)
            ->filterTable('governance_dues', 'voting_blocked')
            ->assertCanSeeTableRecords([$member]);

        // Step 2: Settle remaining ₹35,000 via ViewMember modal -> unlocks full Paid + AGM Eligible Voter!
        Livewire::actingAs($this->admin)
            ->test(ViewMember::class, ['record' => $member->getRouteKey()])
            ->call('openRenewModal')
            ->assertSet('collectAdmissionFee', true)
            ->assertSet('renewalAdmissionFeeRupees', 35000)
            ->set('renewalFeeRupees', 0)
            ->set('renewalTender', 'digital')
            ->call('processRenewMembership');

        $member->refresh();
        $this->assertSame('paid', $member->admission_fee_status);
        $this->assertSame(5000000, $member->admission_fee_paid_amount_paise);
        $this->assertSame(0, $member->admission_fee_balance_paise);
        $this->assertFalse($member->isAdmissionFeeOverdue());
        $this->assertTrue($member->hasPaidAdmissionFee());
        $this->assertTrue($member->isEligibleToVote()['eligible']);

        $bank1020Id = Account::where('code', '1020')->value('id');
        $jnl2 = JournalHeader::where('source_type', 'admission_installment')
            ->latest('id')
            ->firstOrFail();
        $this->assertSame(3500000, (int) $jnl2->lines()->where('account_id', $bank1020Id)->value('debit_paise'));
    }
}
