<?php

namespace App\Domain\Integrations\Adapters;

use App\Domain\Access\Models\AccessAuthorization;
use App\Domain\Access\Models\AccessBridge;
use App\Domain\Access\Models\DeviceMapping;
use App\Domain\Integrations\Contracts\AccessBridgeAdapterInterface;
use RuntimeException;

class SimulatorAccessBridgeAdapter implements AccessBridgeAdapterInterface
{
    public const STATUS_LABEL = 'SIMULATOR - TEST ONLY';

    private string $nextSimulatedOutcome = AccessAuthorization::OUTCOME_GRANTED;

    public function setNextSimulatedOutcome(string $outcome): void
    {
        $this->nextSimulatedOutcome = $outcome;
    }

    public function driverKey(): string
    {
        return 'simulator';
    }

    public function label(): string
    {
        return self::STATUS_LABEL;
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
            'compatibility_status' => 'simulator_only',
            'compatibility_note' => 'In-memory test simulator only. Fails closed in production.',
            'required_vendor_details' => [
                'Controller brand & exact model number',
                'Official SDK / local HTTP / TCP protocol specification',
                'Relay unlock duration & feedback sensor wiring',
                'Card UID output format (8-char Hex vs 10-digit Decimal)',
            ],
        ];
    }

    public function triggerRelayUnlock(DeviceMapping $device, AccessAuthorization $authorization): array
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Access bridge simulator cannot execute relay unlocks in production environment.');
        }

        $outcome = $this->nextSimulatedOutcome;
        $detail = match ($outcome) {
            AccessAuthorization::OUTCOME_GATE_FAILED => "Simulated hardware relay failure on {$device->device_identifier}.",
            AccessAuthorization::OUTCOME_UNKNOWN => "Simulated communication timeout after unlock command on {$device->device_identifier}.",
            default => "Simulated relay unlocked on {$device->device_identifier} for {$authorization->authorization_code}.",
        };

        return [
            'outcome' => $outcome,
            'detail' => $detail,
            'is_simulator' => true,
        ];
    }

    public function pushOfflineWhitelist(AccessBridge $bridge, DeviceMapping $device, array $snapshot): array
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Access bridge simulator cannot sync whitelists in production environment.');
        }

        return [
            'pushed' => true,
            'detail' => 'Simulated offline whitelist push accepted (unverified against physical hardware).',
            'is_simulator' => true,
        ];
    }
}
