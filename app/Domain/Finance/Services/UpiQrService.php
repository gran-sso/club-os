<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\BankAccount;
use App\Domain\Shared\Models\SystemSetting;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

class UpiQrService
{
    /**
     * Resolve the club's configured UPI VPA, payee display name, and receipt print preference.
     * Falls back to the primary active BankAccount's `upi_id` when no explicit setting exists.
     *
     * @return array{upi_id: ?string, payee_name: string, print_on_receipts: bool}
     */
    public function resolveClubUpiConfig(): array
    {
        $settingUpi = trim((string) SystemSetting::get('club_upi_id', ''));

        if ($settingUpi === '') {
            $settingUpi = trim((string) (BankAccount::query()
                ->where('is_active', true)
                ->whereNotNull('upi_id')
                ->where('upi_id', '!=', '')
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->value('upi_id') ?? ''));
        }

        $payeeName = trim((string) SystemSetting::get('club_name', config('club.name', 'Malabar Club')));

        return [
            'upi_id' => $settingUpi !== '' ? $settingUpi : null,
            'payee_name' => $payeeName !== '' ? $payeeName : 'Club OS',
            'print_on_receipts' => SystemSetting::getBool('print_upi_qr_on_receipts', true),
        ];
    }

    /**
     * Build a standard NPCI UPI deep-link URI locked to an exact rupee amount.
     */
    public function buildUpiUri(int $amountPaise, ?string $note = null, ?string $upiIdOverride = null): ?string
    {
        if ($amountPaise <= 0) {
            return null;
        }

        $config = $this->resolveClubUpiConfig();
        $upiId = trim((string) ($upiIdOverride ?? $config['upi_id'] ?? ''));
        if ($upiId === '') {
            return null;
        }

        $amountStr = number_format($amountPaise / 100, 2, '.', '');

        $params = [
            'pa' => $upiId,
            'pn' => mb_strimwidth($config['payee_name'], 0, 50, '', 'UTF-8'),
            'am' => $amountStr,
            'cu' => 'INR',
        ];

        $cleanNote = trim((string) preg_replace('/[^\w\s\-#\/\.]/u', '', (string) $note));
        if ($cleanNote !== '') {
            $params['tn'] = mb_strimwidth($cleanNote, 0, 50, '', 'UTF-8');
        }

        return 'upi://pay?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Render a crisp server-side SVG QR code for the given payable amount in paise.
     *
     * @return array{
     *     upi_id: string,
     *     payee_name: string,
     *     amount_paise: int,
     *     amount_rupees: float,
     *     note: string,
     *     upi_uri: string,
     *     svg: string
     * }|null
     */
    public function renderQrPayload(
        int $amountPaise,
        ?string $note = null,
        int $size = 156,
        ?string $upiIdOverride = null
    ): ?array {
        $config = $this->resolveClubUpiConfig();
        $upiId = trim((string) ($upiIdOverride ?? $config['upi_id'] ?? ''));
        $uri = $this->buildUpiUri($amountPaise, $note, $upiId);

        if ($uri === null || $upiId === '') {
            return null;
        }

        $svg = $this->renderSvg($uri, $size);
        if ($svg === null) {
            return null;
        }

        return [
            'upi_id' => $upiId,
            'payee_name' => $config['payee_name'],
            'amount_paise' => $amountPaise,
            'amount_rupees' => round($amountPaise / 100, 2),
            'note' => trim((string) $note),
            'upi_uri' => $uri,
            'svg' => $svg,
        ];
    }

    private function renderSvg(string $payload, int $size): ?string
    {
        if (! class_exists(Writer::class) || ! class_exists(SvgImageBackEnd::class)) {
            return null;
        }

        $renderer = new ImageRenderer(
            new RendererStyle(max(96, $size), 1),
            new SvgImageBackEnd()
        );

        $svg = (new Writer($renderer))->writeString($payload);
        $clean = preg_replace('/^<\?xml[^>]*\?>\s*/i', '', trim($svg)) ?? $svg;

        return preg_replace(
            '/<svg\b/',
            '<svg data-upi-qr-svg="1" class="mx-auto block" role="img" aria-label="Dynamic UPI Payment QR Code"',
            $clean,
            1
        ) ?? $clean;
    }
}
