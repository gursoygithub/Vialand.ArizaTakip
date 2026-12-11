<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FcmToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The phone's push token (Firebase), so request notifications reach the
 * app like the panel's browser notifications.
 */
class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'platform' => ['nullable', 'string', 'in:ios,android'],
        ]);

        // Accepted so sign-in does not fail, but it could never be reached.
        if (FcmToken::isForeign($data['token'])) {
            Log::warning('Mobil uygulama FCM yerine Expo push token gönderdi.', ['user_id' => $request->user()->id]);

            return response()->json(['message' => __('ui.push_not_fcm_token')]);
        }

        FcmToken::upsertForUser($request->user()->id, $data['token'], FcmToken::MOBILE, $data['platform'] ?? null);

        return response()->json(['message' => __('ui.action_done')]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);

        FcmToken::query()
            ->where('user_id', $request->user()->id)
            ->where('token_hash', hash('sha256', $data['token']))
            ->update(['is_active' => false]);

        return response()->json(['message' => __('ui.action_done')]);
    }
}
