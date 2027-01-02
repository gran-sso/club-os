<?php

namespace App\Http\Controllers\Api;

use App\Domain\Billing\Services\KotPrintService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PrintRelayController extends Controller
{
    protected function authorizeRelay(Request $request, KotPrintService $kotService): void
    {
        $token = $request->bearerToken() ?: $request->header('X-Print-Relay-Token');
        if (! $kotService->verifyRelayToken($token)) {
            abort(401, 'Unauthorized: invalid or unconfigured print relay token.');
        }
    }

    public function pullPending(Request $request, KotPrintService $kotService): JsonResponse
    {
        $this->authorizeRelay($request, $kotService);

        $limit = max(1, min(50, (int) $request->query('limit', 20)));
        $stationCode = $request->query('station_code');

        return response()->json($kotService->pullPendingJobsForRelay($limit, is_string($stationCode) ? $stationCode : null));
    }

    public function acknowledge(Request $request, KotPrintService $kotService): JsonResponse
    {
        $this->authorizeRelay($request, $kotService);

        $validated = $request->validate([
            'job_id' => 'required|integer|exists:kot_print_jobs,id',
            'status' => 'required|string|in:printed,failed',
            'error_message' => 'nullable|string|max:240',
        ]);

        $job = $kotService->acknowledgeJob(
            jobId: (int) $validated['job_id'],
            status: $validated['status'],
            errorMessage: $validated['error_message'] ?? null
        );

        return response()->json([
            'job_id' => $job->id,
            'job_number' => $job->job_number,
            'print_status' => $job->print_status,
            'attempts' => $job->attempts,
        ]);
    }

    public function heartbeat(Request $request, KotPrintService $kotService): JsonResponse
    {
        $this->authorizeRelay($request, $kotService);

        $stationCode = $request->input('station_code');

        return response()->json($kotService->recordHeartbeat(is_string($stationCode) ? $stationCode : null));
    }
}
