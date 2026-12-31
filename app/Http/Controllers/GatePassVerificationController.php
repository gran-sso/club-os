<?php

namespace App\Http\Controllers;

use App\Domain\Access\Services\MemberGateTokenService;
use App\Domain\Shared\Models\SystemSetting;
use Illuminate\View\View;

class GatePassVerificationController extends Controller
{
    /**
     * Public mobile-friendly verification badge rendered when a phone camera scans a member's QR pass.
     * Displays only non-sensitive gate standing details (never wallet balance, phone, or KYC docs).
     */
    public function show(string $token, MemberGateTokenService $gateTokens): View
    {
        $result = $gateTokens->verifyToken($token);

        return view('gate-pass.verify', [
            'clubName' => SystemSetting::get('club_name', config('club.name', 'Malabar Club')),
            'result' => $result,
            'member' => $result['member'],
            'card' => $result['card'],
            'expiresAt' => $result['expires_at'],
        ]);
    }
}
