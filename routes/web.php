<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\KeycloakController;
use App\Models\FcmToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')
    ->controller(AuthController::class)
    ->middleware('guest')
    ->group(function () {
        Route::get('/', 'showLoginForm')->name('login');
        Route::post('/', 'login')->name('login.submit');
    });

Route::prefix('auth')
    ->controller(KeycloakController::class)
    ->middleware('guest')
    ->group(function () {
        Route::get('/keycloak', 'redirect')->name('login.keycloak');
        Route::get('/callback', 'callback')->name('login.keycloak.callback');
    });

/**
 * An attachment of a request, for whoever may see the request.
 */
Route::get('/ek/{media}', AttachmentController::class)
    ->whereNumber('media')
    ->middleware('auth')
    ->name('attachments.show');

/**
 * The browser's push service worker, with this site's Firebase web settings.
 */
Route::get('/firebase-messaging-sw.js', fn () => response(view('push.service-worker')->render(), 200, [
    'Content-Type' => 'application/javascript; charset=UTF-8',
    'Cache-Control' => 'no-cache',
]))->name('fcm.service-worker');

/**
 * FCM token registration. Frontend posts the token returned by
 * getToken() in fcm-init.blade.php; we upsert it into fcm_tokens
 * (idempotent on re-registration, also reactivates a previously
 * deactivated token if the same browser reconnects).
 */
Route::post('/fcm/token', function (Request $request) {
    if (! auth()->check()) {
        return response()->json(['ok' => false, 'reason' => 'unauthenticated'], 401);
    }

    $token = (string) $request->input('token');
    if ($token === '') {
        return response()->json(['ok' => false, 'reason' => 'token required'], 422);
    }

    FcmToken::upsertForUser(auth()->id(), $token);

    return response()->json(['ok' => true]);
})->middleware(['web', 'auth'])->name('fcm.token.register');
