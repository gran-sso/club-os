<?php

use App\Http\Controllers\Api\AccessBridgeController;
use App\Http\Controllers\Api\PrintRelayController;
use App\Http\Controllers\Api\TallyBridgeController;
use Illuminate\Support\Facades\Route;

Route::prefix('integrations/tally')
    ->middleware('throttle:60,1')
    ->group(function () {
        Route::get('/pending', [TallyBridgeController::class, 'pullPending'])->name('api.tally.pending');
        Route::post('/ack', [TallyBridgeController::class, 'acknowledgeBatch'])->name('api.tally.ack');
        Route::get('/masters', [TallyBridgeController::class, 'downloadMasters'])->name('api.tally.masters');
    });

Route::prefix('integrations/access-bridge')
    ->middleware('throttle:120,1')
    ->group(function () {
        Route::post('/authorize', [AccessBridgeController::class, 'authorizeEntry'])->name('api.access-bridge.authorize');
        Route::post('/outcome', [AccessBridgeController::class, 'reportOutcome'])->name('api.access-bridge.outcome');
        Route::get('/snapshot', [AccessBridgeController::class, 'snapshot'])->name('api.access-bridge.snapshot');
        Route::post('/sync-events', [AccessBridgeController::class, 'syncEvents'])->name('api.access-bridge.sync-events');
    });

Route::prefix('integrations/print-relay')
    ->middleware('throttle:120,1')
    ->group(function () {
        Route::get('/pending', [PrintRelayController::class, 'pullPending'])->name('api.print-relay.pending');
        Route::post('/ack', [PrintRelayController::class, 'acknowledge'])->name('api.print-relay.ack');
        Route::post('/heartbeat', [PrintRelayController::class, 'heartbeat'])->name('api.print-relay.heartbeat');
    });

