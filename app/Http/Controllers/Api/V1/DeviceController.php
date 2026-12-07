<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FcmToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The phone's push token (Firebase), so request notifications reach the
 * app like the panel's browser notifications.
 */
class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:4096']]);

        FcmToken::upsertForUser($request->user()->id, $data['token']);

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
