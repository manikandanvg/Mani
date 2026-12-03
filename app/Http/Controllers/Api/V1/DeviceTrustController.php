<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\DeviceTrustService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Trusted device (board 2026-12-03) — the check the app runs on every open.
 *
 *   POST /device-trust/challenge {device_uid}  → a fresh challenge + whether Google is due
 *   POST /device-trust/report    {device_uid, challenge, public_key, signature, screen_lock,
 *                                 sim_state, integrity_token?…} → the checklist
 */
class DeviceTrustController extends Controller
{
    public function __construct(protected DeviceTrustService $trust)
    {
    }

    public function challenge(Request $request): JsonResponse
    {
        $data = $request->validate(['device_uid' => ['required', 'string', 'max:64']]);

        return response()->json($this->trust->challenge($this->member($request), $data['device_uid']));
    }

    public function report(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_uid' => ['required', 'string', 'max:64'],
            'challenge' => ['required', 'string', 'max:120'],
            'public_key' => ['nullable', 'string', 'max:1000'],
            'key_hardware' => ['nullable', 'boolean'],
            'signature' => ['nullable', 'string', 'max:400'],
            'screen_lock' => ['nullable', 'boolean'],
            'sim_state' => ['nullable', 'in:match,mismatch,unknown'],
            'integrity_token' => ['nullable', 'string', 'max:20000'],
            'integrity_error' => ['nullable', 'string', 'max:300'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:24'],
        ]);

        return response()->json($this->trust->report($this->member($request), $data));
    }

    protected function member(Request $request): Member
    {
        $user = $request->user();
        abort_unless($user instanceof Member, 403, 'This area is for distributors.');

        return $user;
    }
}
