<?php

namespace App\Domain\Access\Services;

use App\Domain\Membership\Models\Card;
use App\Domain\Membership\Models\Member;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\Carbon;

class MemberGateTokenService
{
    public const TOKEN_PREFIX = 'MCG1';
    public const DEFAULT_TTL_SECONDS = 300; // 5 minutes anti-screenshot window

    /**
     * Generate a compact HMAC-SHA256 signed, expiring gate pass token & verification URL.
     *
     * @return array{token: string, url: string, expires_at: Carbon, expires_at_ts: int}
     */
    public function generateToken(Member $member, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): array
    {
        $ttl = max(30, $ttlSeconds);
        $expiresAt = now()->addSeconds($ttl);
        $expiresAtTs = $expiresAt->timestamp;
        $sig = $this->sign((int) $member->id, $expiresAtTs);
        $token = self::TOKEN_PREFIX . ".{$member->id}.{$expiresAtTs}.{$sig}";

        return [
            'token' => $token,
            'url' => route('gate-pass.verify', ['token' => $token]),
            'expires_at' => $expiresAt,
            'expires_at_ts' => $expiresAtTs,
        ];
    }

    /**
     * Render a crisp inline SVG QR code suitable for phones and optical gate scanners.
     * Returns null safely if BaconQrCode is absent on a partial deploy so JS fallback renders it.
     */
    public function renderQrSvg(string $payload, int $size = 180): ?string
    {
        if (! class_exists(Writer::class) || ! class_exists(SvgImageBackEnd::class)) {
            return null;
        }

        $renderer = new ImageRenderer(
            new RendererStyle($size, 1),
            new SvgImageBackEnd()
        );
        $svg = (new Writer($renderer))->writeString($payload);

        // Strip XML prolog so inline HTML embedding stays valid
        $clean = preg_replace('/^<\?xml[^>]*\?>\s*/i', '', trim($svg)) ?? $svg;

        return preg_replace(
            '/<svg\b/',
            '<svg data-qr-ssr="1" class="w-full h-full block" role="img" aria-label="Scannable Security Gate QR Code"',
            $clean,
            1
        ) ?? $clean;
    }

    /**
     * Extract an MCG1 token from either a raw token string or a scanned /gate-pass/{token} URL.
     */
    public function extractToken(?string $rawInput): ?string
    {
        $trimmed = trim((string) $rawInput);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/\b(MCG1\.\d+\.\d+\.[a-f0-9]{20})\b/i', $trimmed, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Cryptographically verify an MCG1 gate token and confirm member active standing.
     *
     * @return array{valid: bool, status: string, reason: string, member: ?Member, card: ?Card, expires_at: ?Carbon}
     */
    public function verifyToken(?string $rawInput, ?Carbon $at = null): array
    {
        $token = $this->extractToken($rawInput);
        if (! $token) {
            return [
                'valid' => false,
                'status' => 'invalid',
                'reason' => 'Malformed or unrecognized digital gate QR token.',
                'member' => null,
                'card' => null,
                'expires_at' => null,
            ];
        }

        $parts = explode('.', $token);
        if (count($parts) !== 4 || $parts[0] !== self::TOKEN_PREFIX) {
            return [
                'valid' => false,
                'status' => 'invalid',
                'reason' => 'Invalid digital gate token structure.',
                'member' => null,
                'card' => null,
                'expires_at' => null,
            ];
        }

        [, $memberIdRaw, $expiresTsRaw, $sig] = $parts;
        $memberId = (int) $memberIdRaw;
        $expiresTs = (int) $expiresTsRaw;
        $expectedSig = $this->sign($memberId, $expiresTs);

        if (! hash_equals($expectedSig, strtolower($sig))) {
            return [
                'valid' => false,
                'status' => 'invalid',
                'reason' => 'Digital gate QR signature verification failed.',
                'member' => null,
                'card' => null,
                'expires_at' => null,
            ];
        }

        $now = $at ?? now();
        $expiresAt = Carbon::createFromTimestamp($expiresTs);
        if ($now->timestamp > $expiresTs) {
            return [
                'valid' => false,
                'status' => 'expired',
                'reason' => 'Digital gate QR token has expired. Ask the member to tap Refresh on their card.',
                'member' => null,
                'card' => null,
                'expires_at' => $expiresAt,
            ];
        }

        $member = Member::with(['person', 'category', 'activeCard', 'wallet'])->find($memberId);
        if (! $member) {
            return [
                'valid' => false,
                'status' => 'invalid',
                'reason' => 'Member record linked to digital gate QR was not found.',
                'member' => null,
                'card' => null,
                'expires_at' => $expiresAt,
            ];
        }

        if (! $member->isActive($now)) {
            $statusValue = $member->status instanceof \BackedEnum ? $member->status->value : (string) $member->status;

            return [
                'valid' => false,
                'status' => 'denied',
                'reason' => "Member {$member->membership_number} standing is {$statusValue}.",
                'member' => $member,
                'card' => $member->activeCard,
                'expires_at' => $expiresAt,
            ];
        }

        return [
            'valid' => true,
            'status' => 'active',
            'reason' => 'Verified active club member digital gate pass.',
            'member' => $member,
            'card' => $member->activeCard,
            'expires_at' => $expiresAt,
        ];
    }

    private function sign(int $memberId, int $expiresAtTs): string
    {
        $secret = (string) config('app.key');

        return substr(hash_hmac('sha256', self::TOKEN_PREFIX . ":{$memberId}:{$expiresAtTs}", $secret), 0, 20);
    }
}
