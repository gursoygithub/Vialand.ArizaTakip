<?php

use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\TicketActionController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Services\TicketActionRules;
use Illuminate\Support\Facades\Route;

/*
 * Mobile app API. Every route needs the GYS mobile token and acts with the
 * person's own panel account and rights (see AuthenticateMobileUser).
 */
Route::prefix('v1')
    ->middleware(['mobile.auth', 'throttle:mobile'])
    ->name('api.v1.')
    ->group(function (): void {
        Route::get('me', [MeController::class, 'show'])->name('me');
        Route::get('lookups', [LookupController::class, 'index'])->name('lookups');
        Route::get('watcher-candidates', [LookupController::class, 'watcherCandidates'])->name('watcher-candidates');

        Route::get('tickets', [TicketController::class, 'index'])->name('tickets.index');
        Route::post('tickets', [TicketController::class, 'store'])->name('tickets.store');
        Route::get('tickets/{ticket}', [TicketController::class, 'show'])->whereNumber('ticket')->name('tickets.show');
        Route::get('tickets/{ticket}/options', [TicketController::class, 'options'])->whereNumber('ticket')->name('tickets.options');
        Route::post('tickets/{ticket}/actions/{action}', [TicketActionController::class, 'store'])
            ->whereNumber('ticket')
            ->whereIn('action', [...TicketActionRules::ALL, TicketActionRules::EDIT_NOTE])
            ->name('tickets.actions');

        Route::post('devices', [DeviceController::class, 'store'])->name('devices.store');
        Route::delete('devices', [DeviceController::class, 'destroy'])->name('devices.destroy');
    });
