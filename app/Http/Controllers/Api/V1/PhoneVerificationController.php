<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PhoneVerification;
use App\Services\Phone\MissedCallVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Missed-call number verification for the trusted-device registration (board 2026-11-02).
 * Public (the user is not signed in yet), rate-limited; the number must belong to an active
 * distributor. The app shows the dial number, opens the dialer, then polls status().
 */
class PhoneVerificationController extends Controller
{
    public function start(Request $request, MissedCallVerification $svc): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'purpose' => ['nullable', 'in:registration,number_change,device'],
            'device_uid' => ['nullable', 'string', 'max:80'],
        ]);
        $row = $svc->start($data['phone'], $data['purpose'] ?? 'registration', $data['device_uid'] ?? null, $request->ip());

        // the secret goes out here and only here: to the phone that started the attempt
        return response()->json($this->payload($row) + ['secret' => $row->secret]);
    }

    /**
     * POST /auth/phone/login {verification_id, phone, secret, device_name?} — OTP-less sign-in
     * (board 2026-12-02): the number was proved by a missed call or a coded SMS to the L-BOX,
     * and the phone that started the attempt (it alone holds the secret) is signed in. Once.
     */
    public function login(Request $request, MissedCallVerification $svc): JsonResponse
    {
        $data = $request->validate([
            'verification_id' => ['required', 'integer'],
            'phone' => ['required', 'string', 'max:20'],
            'secret' => ['required', 'string', 'max:64'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);
        $row = PhoneVerification::find($data['verification_id']);
        abort_unless($row && filled($row->secret) && hash_equals((string) $row->secret, $data['secret'])
            && MissedCallVerification::digits($data['phone']) === $row->phone, 404);
        abort_unless($row->status === PhoneVerification::STATUS_VERIFIED, 422, 'This number is not verified yet.');
        abort_if($row->consumed_at !== null, 422, 'This verification was already used — start again.');
        abort_if($row->verified_at === null || $row->verified_at->lt(now()->subMinutes(15)), 422, 'The verification has expired — start again.');

        $member = \App\Models\Member::whereKey($row->member_id)->where('status', 'active')->first();
        abort_unless($member, 422, 'This number is not registered with Lord Jeweller. Contact your dealer.');

        $row->forceFill(['consumed_at' => now()])->save();
        $member->load(['branch', 'rank', 'wallet']);
        // Verified = approved, no Head Office step (user 2026-12-02). One active phone per
        // distributor: the sessions of any earlier phone end, and the distributor is told.
        $hadSession = $member->tokens()->exists();
        $member->tokens()->delete();
        if ($hadSession) {
            \App\Services\Push\Notifier::to($member, 'system', 'Signed in on a phone',
                'Your account was just signed in on ' . ($data['device_name'] ?? 'a phone') . ' after verifying your number. Any earlier phone was signed out. '
                    . 'If this was not you, contact your branch or Head Office at once.', route: '/profile');
        }
        \App\Services\Activity\ActivityLogger::log('communication', 'otpless_login',
            'Signed in without OTP (' . ($row->verified_by === 'sms' ? 'coded SMS' : 'missed call') . ')',
            ['member' => $member, 'channel' => 'lbox', 'status' => 'ok', 'details' => ['device_uid' => $row->device_uid, 'verification' => $row->id]]);

        return response()->json([
            'token' => $member->createToken($data['device_name'] ?? 'mobile')->plainTextToken,
            'mode' => 'distributor',
            'member' => new \App\Http\Resources\MemberResource($member),
            'customer' => null,
        ]);
    }

    public function status(Request $request, PhoneVerification $verification, MissedCallVerification $svc): JsonResponse
    {
        // the id alone is guessable; the caller must also know the number it started with
        abort_unless(MissedCallVerification::digits($request->query('phone')) === $verification->phone, 404);

        return response()->json($this->payload($svc->status($verification)));
    }

    protected function payload(PhoneVerification $row): array
    {
        return [
            'id' => $row->id,
            'status' => $row->status,
            'dial_number' => $row->dial_number,
            'expires_at' => $row->expires_at?->toIso8601String(),
            'verified_at' => $row->verified_at?->toIso8601String(),
            // the L-BOX SIM also takes a text: the fallback when the line is busy
            'sms_number' => $row->provider === 'lbox' ? $row->dial_number : null,
            // board 2026-12-02: the SMS must carry this text — the server checks the code in it
            'sms_body' => $row->provider === 'lbox' ? MissedCallVerification::smsBody($row) : null,
            'verified_by' => $row->verified_by,
            // two phones are verifying this number: the missed call is refused, the coded SMS decides
            'sms_only' => $row->status === PhoneVerification::STATUS_PENDING && MissedCallVerification::smsOnly($row->phone),
            'instruction' => 'Give a missed call to ' . $row->dial_number . ' from ' . $row->phone . '. It cuts after one ring and costs nothing.'
                . ($row->provider === 'lbox' && filled($row->sms_code) ? ' If the line is busy, send the SMS "' . MissedCallVerification::smsBody($row) . '" to the same number instead.' : ''),
        ];
    }
}
