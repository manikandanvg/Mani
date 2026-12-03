<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Member;
use App\Models\MobileDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * My Profile (item 21) + the mobile device registry (items 16/17b).
 *
 * Profile: basic info (email, dob, address, city, pincode, UPI) editable from the
 * app, plus a photo that uploads to the server. Device registry: each app install
 * reports its stable device uid, platform and biometric-unlock enrollment so HQ
 * can see every phone a distributor signs in from.
 */
class ProfileController extends Controller
{
    /** GET /member/profile — everything the profile card shows/edits. */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($this->member($request))]);
    }

    /** POST /member/profile — update the editable basics. */
    public function update(Request $request): JsonResponse
    {
        $member = $this->member($request);

        // Board 2026-12-02: ONLY these may be changed by the distributor — date of birth, the
        // nominee and the bank account. Everything else is changed by the branch / Head Office.
        // Spaces and dashes in the account number / IFSC are forgiven, as on the branch form.
        foreach (['bank_acno', 'ifsc'] as $f) {
            if ($request->has($f)) {
                $request->merge([$f => strtoupper((string) preg_replace('/[\s\-]+/', '', (string) $request->input($f))) ?: null]);
            }
        }
        $data = $request->validate([
            'dob' => ['sometimes', 'nullable', 'date', 'before:today'],
            'nominee_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'nominee_relation' => ['sometimes', 'nullable', 'string', 'max:60'],
            'nominee_age' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
            'nominee_phone' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9+\s]{7,15}$/'],
            'bank_holder' => ['sometimes', 'nullable', 'string', 'max:150'],
            'bank_acno' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-Z]{6,24}$/'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'ifsc' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'upi' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        $member->fill($data)->save();

        return response()->json(['ok' => true, 'data' => $this->present($member->refresh())]);
    }

    /** POST /member/profile/photo — multipart {photo}; stored on the public disk. */
    public function photo(Request $request): JsonResponse
    {
        $member = $this->member($request);

        $request->validate([
            'photo' => ['required', 'image', 'max:6144'],   // ≤6 MB
        ]);

        $path = $request->file('photo')->store('members', 'public');
        $member->update(['photo_path' => $path]);

        return response()->json([
            'ok' => true,
            'photo_url' => ProductResource::imageUrl($path),
        ]);
    }

    /**
     * POST /device-registry — upsert this install. {device_uid, device_name?,
     * platform?, biometric_enabled?, app_version?}. Called at login and whenever
     * biometric unlock is toggled.
     */
    public function registerDevice(Request $request): JsonResponse
    {
        $member = $this->member($request);

        $data = $request->validate([
            'device_uid' => ['required', 'string', 'max:64'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', 'in:android,ios'],
            'biometric_enabled' => ['nullable', 'boolean'],
            'app_version' => ['nullable', 'string', 'max:24'],
        ]);

        $device = MobileDevice::updateOrCreate(
            ['device_uid' => $data['device_uid']],
            array_filter([
                'member_id' => $member->id,     // device follows the signed-in distributor
                'phone' => $member->phone,
                'device_name' => $data['device_name'] ?? null,
                'platform' => $data['platform'] ?? null,
                'app_version' => $data['app_version'] ?? null,
            ], fn ($v) => $v !== null) + [
                'biometric_enabled' => (bool) ($data['biometric_enabled'] ?? false),
                'last_seen_at' => now(),
            ],
        );

        return response()->json(['ok' => true, 'device_id' => $device->id]);
    }

    protected function present(Member $member): array
    {
        return [
            'member_code' => $member->member_code,
            'name' => $member->name,
            'phone' => $member->phone,
            'email' => $member->email,
            'dob' => optional($member->dob)->toDateString(),
            'address' => $member->address,
            'city' => $member->city,
            'pincode' => $member->pincode,
            'upi' => $member->upi,
            'photo_url' => ProductResource::imageUrl($member->photo_path),
            // Board 2026-12-02: the complete profile, shown as a grid. `editable` names the only
            // fields the app may send back.
            'father_name' => $member->father_name,
            'taluka' => $member->taluka,
            'district' => $member->district,
            'state' => $member->state,
            'country' => $member->country,
            'joined_on' => optional($member->joined_on)->toDateString(),
            'rank' => $member->rank ? (\App\Support\Translatable::pick($member->rank->name) ?: $member->rank->code) : null,
            'pan_masked' => filled($member->pan) ? str_repeat('X', max(0, strlen($member->pan) - 4)) . substr($member->pan, -4) : null,
            'aadhaar_masked' => filled($member->aadhaar) ? 'XXXX XXXX ' . substr(preg_replace('/\D/', '', $member->aadhaar), -4) : null,
            'nominee_name' => $member->nominee_name,
            'nominee_relation' => $member->nominee_relation,
            'nominee_age' => $member->nominee_age !== null ? (int) $member->nominee_age : null,
            'nominee_phone' => $member->nominee_phone,
            'bank_holder' => $member->bank_holder,
            'bank_acno' => $member->bank_acno,
            'bank_name' => $member->bank_name,
            'ifsc' => $member->ifsc,
            'editable' => ['dob', 'nominee_name', 'nominee_relation', 'nominee_age', 'nominee_phone',
                'bank_holder', 'bank_acno', 'bank_name', 'ifsc', 'upi'],
            'branch' => $this->branchOf($member),
            // board 2026-12-03: the distributor sees their own change log under the profile
            'changes' => \App\Models\MemberChange::where('member_id', $member->id)->latest('id')->limit(20)->get()
                ->map(fn (\App\Models\MemberChange $c) => [
                    'id' => $c->id,
                    'date' => optional($c->created_at)->toIso8601String(),
                    'kind' => $c->kind,
                    'what' => \App\Models\MemberChange::KINDS[$c->kind] ?? ucfirst((string) $c->kind),
                    'first' => (bool) $c->is_first,
                    'before' => $c->kind === 'bank' ? self::maskBank($c->describe('old')) : null,
                    'after' => $c->kind === 'bank' ? self::maskBank($c->describe('new')) : null,
                    'by' => $c->source === 'app' ? 'You (app)' : 'Head Office / branch',
                ])->values(),
            'kyc' => [
                'pan_set' => filled($member->pan),
                'pan_verified' => (bool) $member->pan_verified,
                'aadhaar_set' => filled($member->aadhaar),
                'aadhaar_verified' => (bool) $member->aadhaar_verified,
                'aadhaar_doc_uploaded' => filled($member->aadhaar_doc_path),
                'rekyc_required' => \App\Models\KycSetting::rekycRequiredFor($member),
            ],
        ];
    }

    /**
     * The branch a dealer runs, and whether its own bank details are on file (board 2026-12-02:
     * "if the distributor has a branch, check that its bank details exist"). Null for a
     * distributor without a branch login.
     */
    protected function branchOf(Member $member): ?array
    {
        $branch = $member->user_id
            ? \App\Models\Branch::whereKey(\App\Models\User::whereKey($member->user_id)->value('branch_id'))->first()
            : null;
        if (! $branch) {
            return null;
        }

        return [
            'name' => $branch->name,
            'bank_details_set' => filled($branch->bank_acno) && filled($branch->bank_ifsc),
        ];
    }

    /** Account numbers in the change log show their last four digits only. */
    protected static function maskBank(string $text): string
    {
        return (string) preg_replace_callback('/(Account number )(\S+)/', fn ($m) => $m[1] . str_repeat('X', max(0, strlen($m[2]) - 4)) . substr($m[2], -4), $text);
    }

    protected function member(Request $request): Member
    {
        $user = $request->user();
        abort_unless($user instanceof Member, 403, 'This area is for distributors.');

        return $user;
    }
}
