<?php

namespace App\Domain\Integrations\Adapters;

use App\Domain\Access\Models\AccessAuthorization;
use App\Domain\Access\Models\AccessBridge;
use App\Domain\Access\Models\DeviceMapping;
use App\Domain\Integrations\Contracts\AccessBridgeAdapterInterface;

/**
 * Replaceable LAN HTTP adapter contract for networked RFID / Biometric controllers.
 * Physical vendor compatibility remains unverified until exact hardware brand, model,
 * firmware version, and vendor SDK/API docs are provided and bench-tested.
 */
class VendorHttpLanBridgeAdapter implements AccessBridgeAdapterInterface
{
    public function driverKey(): string
    {
        return 'http_lan_bridge';
    }

    public function label(): string
    {
        return 'LAN Pull-Bridge (Vendor Hardware Compatibility Unverified)';
    }

    public function isProductionHardwareVerified(): bool
    {
        return false;
    }

    public function getCompatibilityStatus(): array
    {
        return [
            'driver' => $this->driverKey(),
            'label' => $this->label(),
            'is_verified_hardware' => false,
            'compatibility_status' => 'unverified_pending_vendor_sdk',
            'compatibility_note' => 'Laravel exposes authenticated Pull-Bridge endpoints (/api/integrations/access-bridge/*). Physical door relay & biometric sync compatibility is unverified until vendor brand, model, firmware, and SDK/API specification are supplied.',
            'required_vendor_details' => [
                'Controller / terminal manufacturer (e.g. ZKTeco, eSSL, Matrix, Suprema, Hikvision)',
                'Exact device model number & firmware release',
                'Supported LAN protocol / SDK (REST/Webhook, Pull-SDK, Push HTTP ADMS, OS/Wiegand controller)',
                'RFID card frequency & UID encoding (10-digit Decimal vs 8-char Big/Little-Endian Hex)',
                'Biometric template ownership (confirmed stored solely on controller; Laravel stores device_user_id only)',
            ],
        ];
    }

    public function triggerRelayUnlock(DeviceMapping $device, AccessAuthorization $authorization): array
    {
        // Cloud app does not connect directly to local LAN controller ports;
        // the LAN Pull-Bridge agent fetches authorizations and reports confirmed outcomes.
        return [
            'outcome' => AccessAuthorization::OUTCOME_UNKNOWN,
            'detail' => "Awaiting local LAN Pull-Bridge acknowledgement for {$device->device_identifier}.",
            'is_simulator' => false,
        ];
    }

    public function pushOfflineWhitelist(AccessBridge $bridge, DeviceMapping $device, array $snapshot): array
    {
        return [
            'pushed' => false,
            'detail' => 'LAN Pull-Bridge agent pulls the signed whitelist via GET /api/integrations/access-bridge/snapshot.',
            'is_simulator' => false,
        ];
    }
}
