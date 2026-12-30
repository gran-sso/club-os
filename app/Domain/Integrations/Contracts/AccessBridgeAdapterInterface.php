<?php

namespace App\Domain\Integrations\Contracts;

use App\Domain\Access\Models\AccessAuthorization;
use App\Domain\Access\Models\AccessBridge;
use App\Domain\Access\Models\DeviceMapping;

interface AccessBridgeAdapterInterface
{
    public function driverKey(): string;

    public function label(): string;

    public function isProductionHardwareVerified(): bool;

    /**
     * @return array<string, mixed>
     */
    public function getCompatibilityStatus(): array;

    /**
     * Send unlock command to local door/turnstile hardware using single-use authorization.
     *
     * @return array{outcome: string, detail: string, is_simulator: bool}
     */
    public function triggerRelayUnlock(DeviceMapping $device, AccessAuthorization $authorization): array;

    /**
     * Push pre-authorized offline entitlement whitelist to a LAN bridge/controller.
     * Never transfers raw biometric templates or prepaid wallet balances.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{pushed: bool, detail: string, is_simulator: bool}
     */
    public function pushOfflineWhitelist(AccessBridge $bridge, DeviceMapping $device, array $snapshot): array;
}
