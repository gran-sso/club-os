<?php

namespace Tests\Feature;

use App\Domain\Access\Services\MemberGateTokenService;
use App\Domain\Billing\Models\Counter;
use App\Domain\Billing\Services\ShiftService;
use App\Domain\Facility\Services\FacilityUsageService;
use App\Domain\Membership\Models\Card;
use App\Domain\Membership\Models\Member;
use App\Domain\Shared\Enums\MemberStatus;
use App\Domain\Tariff\Models\Facility;
use App\Filament\Pages\FacilityCheckInPage;
use App\Livewire\CounterPos;
use App\Livewire\Member\MemberDashboard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MemberGateQrPassTest extends TestCase
{
    use RefreshDatabase;

    protected Member $member;
    protected User $reception;
    protected User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->member = Member::with(['person', 'category'])->where('membership_number', 'MC-001')->firstOrFail();
        $this->reception = User::where('email', 'reception@malabarclub.local')->firstOrFail();
        $this->cashier = User::where('email', 'cashier1@malabarclub.local')->firstOrFail();
    }

    public function test_member_pwa_renders_real_scannable_qr_svg_and_large_modal(): void
    {
        Livewire::actingAs($this->member, 'member')
            ->test(MemberDashboard::class)
            ->assertSeeHtml('aria-label="Scannable Security Gate QR Code"')
            ->assertSee('Live QR')
            ->call('openQrModal')
            ->assertSet('showQrModal', true)
            ->assertSee('Digital Gate Pass')
            ->assertSee('MCG1.');
    }

    public function test_gate_pass_verification_route_validates_signature_expiry_and_member_standing(): void
    {
        $service = app(MemberGateTokenService::class);
        $generated = $service->generateToken($this->member);

        // 1. Valid QR URL displays non-sensitive active verification badge (hides phone & wallet balance)
        $this->get($generated['url'])
            ->assertOk()
            ->assertSee('Active Club Standing')
            ->assertSee($this->member->name)
            ->assertSee($this->member->membership_number)
            ->assertDontSee($this->member->person->phone);

        // 2. Tampered signature is rejected cleanly
        $tampered = substr($generated['url'], 0, -4) . '0000';
        $this->get($tampered)
            ->assertOk()
            ->assertSee('Verification Denied')
            ->assertSee('signature verification failed');

        // 3. Expired QR token is rejected cleanly
        $this->travel(6)->minutes();
        $this->get($generated['url'])
            ->assertOk()
            ->assertSee('Gate Token Expired');
        $this->travelBack();

        // 4. Suspended member is denied cleanly
        $fresh = $service->generateToken($this->member);
        $this->member->update(['status' => MemberStatus::SUSPENDED]);
        $this->get($fresh['url'])
            ->assertOk()
            ->assertSee('Verification Denied')
            ->assertSee('suspended');
    }

    public function test_facility_check_in_and_pos_accept_scanned_qr_even_when_rfid_card_is_pending(): void
    {
        // Simulate a newly admitted member with no physical RFID card issued yet (CARD-PENDING)
        Card::where('cardable_type', Member::class)->where('cardable_id', $this->member->id)->delete();

        $service = app(MemberGateTokenService::class);
        $generated = $service->generateToken($this->member);

        // FacilityUsageService resolves scanned QR URL cleanly
        $resolved = app(FacilityUsageService::class)->resolveToken(cardOrPassToken: $generated['url']);
        $this->assertEquals('member', $resolved['type']);
        $this->assertEquals($this->member->id, $resolved['member']->id);

        // FacilityCheckInPage live lookup via scanned QR URL (and webcam button rendered)
        $facility = Facility::where('is_active', true)->firstOrFail();
        Livewire::actingAs($this->reception)
            ->test(FacilityCheckInPage::class)
            ->assertSee('Webcam QR')
            ->set('selectedFacilityId', $facility->id)
            ->call('scanCardToken', $generated['url'])
            ->assertSet('selectedMemberId', $this->member->id)
            ->assertSet('errorBanner', null);

        // Counter POS resolves scanned QR URL on active shift (and webcam button rendered)
        $counter = Counter::where('code', 'COUNTER-1')->firstOrFail();
        app(ShiftService::class)->openShift($counter->id, $this->cashier->id, 200000, 'QR POS shift');

        Livewire::actingAs($this->cashier)
            ->test(CounterPos::class)
            ->assertSee('Webcam QR')
            ->call('scanCardToken', $generated['url'])
            ->assertSet('selectedMember.id', $this->member->id)
            ->assertSet('errorMessage', null);
    }

    public function test_facility_check_in_authorization_and_denied_log_handle_long_qr_urls_without_column_truncation(): void
    {
        // Member with NO RFID card (CARD-PENDING) and ₹0 wallet balance scanned via long HTTPS QR URL
        Card::where('cardable_type', Member::class)->where('cardable_id', $this->member->id)->delete();
        $this->member->wallet?->update(['balance_paise' => 0]);

        $service = app(MemberGateTokenService::class);
        $generated = $service->generateToken($this->member);
        $longUrl = 'https://malabar.skysysonline.com/gate-pass/' . $generated['token'];

        $facility = Facility::where('type', 'court')->where('is_active', true)->first()
            ?? Facility::where('is_active', true)->firstOrFail();

        // Authorize & Log Check-In handles insufficient balance denial cleanly without SQL 1406 truncation
        Livewire::actingAs($this->reception)
            ->test(FacilityCheckInPage::class)
            ->set('selectedFacilityId', $facility->id)
            ->set('scanInput', $longUrl)
            ->call('admitEntry')
            ->assertSet('lastActionResult', null);

        $event = \App\Domain\Access\Models\AccessEvent::latest('id')->firstOrFail();
        $this->assertEquals('denied', $event->event_type);
        $this->assertEquals($generated['token'], $event->card_number);
        $this->assertLessThanOrEqual(64, strlen((string) $event->card_number));
        $this->assertStringContainsString('Insufficient wallet balance', (string) $event->reason);
    }
}
