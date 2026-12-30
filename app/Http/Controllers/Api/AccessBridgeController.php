<?php

namespace App\Http\Controllers\Api;

use App\Domain\Access\Models\AccessBridge;
use App\Domain\Access\Services\AccessBridgeService;
use App\Domain\Shared\Exceptions\UnauthorizedActionException;
use App\Domain\Shared\Services\LicenseManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccessBridgeController extends Controller
{
    protected function authorizeBridge(Request $request, AccessBridgeService $service): AccessBridge
    {
        if (! LicenseManager::isActive('hardware_access')) {
            abort(403, 'Module Not Licensed: Biometric & Turnstile Access module is inactive.');
        }

        $token = $request->bearerToken() ?: $request->header('X-Access-Bridge-Token');

        try {
            return $service->authenticateBridge($token);
        } catch (UnauthorizedActionException $e) {
            abort(401, $e->getMessage());
        }
    }

    public function authorizeEntry(Request $request, AccessBridgeService $service): JsonResponse
    {
        $bridge = $this->authorizeBridge($request, $service);

        $validated = $request->validate([
            'device_identifier' => 'required|string|max:64',
            'card_or_pass_token' => 'nullable|string|max:64',
            'biometric_user_id' => 'nullable|string|max:64',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        try {
            $result = $service->authorizeOnlineEntry(
                bridge: $bridge,
                deviceIdentifier: $validated['device_identifier'],
                cardOrPassToken: $validated['card_or_pass_token'] ?? null,
                biometricUserId: $validated['biometric_user_id'] ?? null,
                idempotencyKey: $validated['idempotency_key'] ?? null,
            );

            return response()->json($result);
        } catch (UnauthorizedActionException $e) {
            return response()->json(['authorized' => false, 'reason' => $e->getMessage()], 403);
        }
    }

    public function reportOutcome(Request $request, AccessBridgeService $service): JsonResponse
    {
        $bridge = $this->authorizeBridge($request, $service);

        $validated = $request->validate([
            'device_identifier' => 'required|string|max:64',
            'authorization_code' => 'required|string|max:64',
            'outcome' => 'required|string|in:granted,gate_failed,outcome_unknown',
            'failure_reason' => 'nullable|string|max:255',
        ]);

        try {
            $result = $service->recordOutcomeFromBridge(
                bridge: $bridge,
                deviceIdentifier: $validated['device_identifier'],
                authorizationCode: $validated['authorization_code'],
                outcome: $validated['outcome'],
                failureReason: $validated['failure_reason'] ?? null,
            );

            return response()->json([
                'recorded' => true,
                'outcome' => $result['authorization']->outcome,
                'usage_status' => $result['usage']?->status,
            ]);
        } catch (UnauthorizedActionException $e) {
            return response()->json(['recorded' => false, 'reason' => $e->getMessage()], 403);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['recorded' => false, 'reason' => $e->getMessage()], 422);
        }
    }

    public function snapshot(Request $request, AccessBridgeService $service): JsonResponse
    {
        $bridge = $this->authorizeBridge($request, $service);

        return response()->json($service->buildOfflineSnapshot($bridge));
    }

    public function syncEvents(Request $request, AccessBridgeService $service): JsonResponse
    {
        $bridge = $this->authorizeBridge($request, $service);

        $validated = $request->validate([
            'events' => 'required|array|min:1|max:500',
            'events.*.external_event_id' => 'required|string|max:120',
            'events.*.device_identifier' => 'required|string|max:64',
            'events.*.event_type' => 'required|string|in:granted,denied',
            'events.*.card_number' => 'nullable|string|max:64',
            'events.*.biometric_user_id' => 'nullable|string|max:64',
            'events.*.member_id' => 'nullable|integer',
            'events.*.guest_pass_id' => 'nullable|integer',
            'events.*.reason' => 'nullable|string|max:255',
            'events.*.recorded_at' => 'nullable|date',
        ]);

        return response()->json($service->syncOfflineEvents($bridge, $validated['events']));
    }
}
