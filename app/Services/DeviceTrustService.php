<?php

namespace App\Services;

use App\Models\Member;
use App\Models\MobileDevice;
use App\Models\PhoneVerification;
use App\Models\Setting;
use App\Services\Google\PlayReviews;
use App\Services\Push\Notifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Trusted device (board 2026-12-03). On every app open the phone proves five things:
 *
 *   1. number   — its number was proved by a missed call / coded SMS (or it holds the SIM);
 *   2. sim      — the SIM of the registered number is in the phone;
 *   3. lock     — the phone has a screen lock;
 *   4. key      — it still holds the key made in ITS Keystore at first sign-in: the server sends
 *                 a fresh challenge and checks the signature against the public half it kept;
 *   5. google   — Google Play Integrity says the app is the genuine one on a sound device
 *                 (asked at first sign-in and then once a week — Google's quota).
 *
 * Mode (admin → Mobile Registry → "Device checks"):
 *   off      nothing is asked of the phone;
 *   report   checked and recorded, nobody is stopped (the default — see who would fail first);
 *   enforce  a phone that fails is told to stop, and Head Office is notified.
 */
class DeviceTrustService
{
    public const MODES = ['off' => 'Off', 'report' => 'Report only', 'enforce' => 'Enforce'];

    public const INTEGRITY_EVERY_DAYS = 7;

    public static function mode(): string
    {
        $v = Cache::remember('device-trust-mode', 60, fn () => (string) (Setting::where('group', 'app')->where('key', 'device_checks')->value('value') ?? ''));

        return isset(self::MODES[$v]) ? $v : 'report';
    }

    public static function setMode(string $mode): void
    {
        abort_unless(isset(self::MODES[$mode]), 422, 'Unknown mode.');
        Setting::updateOrCreate(['group' => 'app', 'key' => 'device_checks'], ['value' => $mode, 'type' => 'string']);
        Cache::forget('device-trust-mode');
    }

    public static function integrityConfigured(): bool
    {
        return PlayReviews::keyPath() !== null && filled(config('services.google_play.cloud_project_number'));
    }

    protected static function challengeKey(int $memberId, string $deviceUid): string
    {
        return 'device-trust:challenge:' . $memberId . ':' . md5($deviceUid);
    }

    /**
     * A fresh challenge for this phone, and what the app should send back with it.
     *
     * @return array{mode: string, challenge: string, want_integrity: bool, cloud_project_number: ?string}
     */
    public function challenge(Member $member, string $deviceUid): array
    {
        // url-safe, no padding: it doubles as the Play Integrity nonce
        $challenge = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        Cache::put(self::challengeKey($member->id, $deviceUid), $challenge, now()->addMinutes(5));

        $device = MobileDevice::where('device_uid', $deviceUid)->where('member_id', $member->id)->first();
        $due = ! $device?->integrity_checked_at || $device->integrity_checked_at->lt(now()->subDays(self::INTEGRITY_EVERY_DAYS));

        return [
            'mode' => self::mode(),
            'challenge' => $challenge,
            'want_integrity' => self::mode() !== 'off' && self::integrityConfigured() && $due,
            'cloud_project_number' => self::integrityConfigured() ? (string) config('services.google_play.cloud_project_number') : null,
        ];
    }

    /**
     * What the phone reports for the challenge. Records it on the Mobile Registry and answers
     * with the checklist the app shows.
     *
     * @param array $data device_uid, challenge, public_key?, key_hardware?, signature?, screen_lock?,
     *                    sim_state?, integrity_token?, integrity_error?, device_name?, app_version?
     */
    public function report(Member $member, array $data): array
    {
        $deviceUid = (string) $data['device_uid'];
        $issued = Cache::pull(self::challengeKey($member->id, $deviceUid));
        abort_unless($issued !== null && hash_equals((string) $issued, (string) ($data['challenge'] ?? '')), 422,
            'The check expired — open the app again.');

        $device = MobileDevice::firstOrNew(['device_uid' => $deviceUid]);
        if ((int) $device->member_id !== (int) $member->id) {
            // the phone changed hands (another distributor signed in on it): its record starts again
            $device->fill(['public_key' => null, 'key_hardware' => null, 'integrity' => null, 'integrity_checked_at' => null]);
        }
        $device->member_id = $member->id;
        $device->phone = $member->phone;

        // 4. the key: enrolled the first time, proved every time after
        $presented = filled($data['public_key'] ?? null) ? (string) $data['public_key'] : null;
        $signature = filled($data['signature'] ?? null) ? (string) $data['signature'] : null;
        $keyNote = null;
        if ($presented === null || $signature === null) {
            $keyOk = null;                                    // this build / phone cannot make a key
            $keyNote = 'This phone did not present a device key.';
        } elseif (blank($device->public_key)) {
            $keyOk = self::verify($presented, (string) $issued, $signature);
            if ($keyOk) {
                $device->public_key = $presented;             // enrolled
                $device->key_hardware = (bool) ($data['key_hardware'] ?? false);
            } else {
                $keyNote = 'The device key could not be verified.';
            }
        } elseif (! hash_equals((string) $device->public_key, $presented)) {
            $keyOk = false;
            $keyNote = 'This is not the key this phone registered with.';
        } else {
            $keyOk = self::verify((string) $device->public_key, (string) $issued, $signature);
            $keyNote = $keyOk ? null : 'The device key did not sign the check.';
        }

        // 5. Google
        $integrity = $device->integrity;
        if (filled($data['integrity_token'] ?? null)) {
            $integrity = $this->decodeIntegrity((string) $data['integrity_token'], (string) $issued);
            $device->integrity = $integrity;
            $device->integrity_checked_at = now();
        } elseif (filled($data['integrity_error'] ?? null) && blank($integrity)) {
            $integrity = ['ok' => null, 'error' => mb_substr((string) $data['integrity_error'], 0, 200)];
            $device->integrity = $integrity;
        }

        $lock = array_key_exists('screen_lock', $data) && $data['screen_lock'] !== null ? (bool) $data['screen_lock'] : null;
        $sim = in_array($data['sim_state'] ?? null, ['match', 'mismatch', 'unknown'], true) ? $data['sim_state'] : 'unknown';
        $verified = PhoneVerification::where('member_id', $member->id)->whereNotNull('consumed_at')
            ->where(fn ($q) => $q->where('device_uid', $deviceUid)->orWhereNull('device_uid'))->latest('consumed_at')->first();

        $checks = [
            ['key' => 'number', 'label' => 'Mobile number verified',
                'ok' => $verified !== null || $sim === 'match' ? true : null,
                'detail' => $verified ? 'By ' . ($verified->verified_by === 'sms' ? 'SMS' : 'missed call') . ' on ' . $verified->consumed_at->format('d M Y')
                    : ($sim === 'match' ? 'The SIM is in this phone' : 'Signed in with a code')],
            ['key' => 'sim', 'label' => 'SIM of the registered number in this phone',
                'ok' => $sim === 'match' ? true : ($sim === 'mismatch' ? false : null),
                'detail' => match ($sim) {
                    'match' => 'Present', 'mismatch' => 'The SIMs in this phone carry other numbers', default => 'This SIM does not tell its number',
                }],
            ['key' => 'lock', 'label' => 'Screen lock', 'ok' => $lock,
                'detail' => $lock === null ? 'Could not be read' : ($lock ? 'Set' : 'Set a PIN, pattern, password or fingerprint on this phone')],
            ['key' => 'key', 'label' => 'Device key', 'ok' => $keyOk,
                'detail' => $keyNote ?? ('Held by this phone' . ($device->key_hardware ? ' in secure hardware' : ''))],
            ['key' => 'google', 'label' => 'Google Play protection',
                'ok' => $integrity['ok'] ?? null,
                'detail' => self::integrityDetail($integrity)],
        ];

        // a check that could not be made (null) never fails the phone; only a clear "no" does
        $failed = array_values(array_filter($checks, fn ($c) => $c['ok'] === false));
        $ok = $failed === [];
        $mode = self::mode();

        $wasOk = $device->trust_ok;
        $device->fill([
            'key_ok' => $keyOk, 'screen_lock' => $lock, 'sim_state' => $sim,
            'trust_ok' => $ok, 'trust_failed' => $ok ? null : mb_substr(implode(', ', array_column($failed, 'label')), 0, 255),
            'trust_checked_at' => now(), 'last_seen_at' => now(),
        ] + array_filter([
            'device_name' => $data['device_name'] ?? null, 'app_version' => $data['app_version'] ?? null, 'platform' => 'android',
        ]));
        $device->save();

        $blocked = $mode === 'enforce' && ! $ok;
        if ($blocked && $wasOk !== false) {
            // told once, when the phone turns from sound to failing
            Notifier::admins('Phone blocked — ' . $member->member_code,
                $member->name . ' (' . ($device->device_name ?: 'phone') . ') failed: ' . $device->trust_failed . '.',
                \App\Filament\Resources\MobileDeviceResource::getUrl('index', ['tableSearch' => $member->member_code]));
        }

        return [
            'mode' => $mode,
            'ok' => $ok,
            'blocked' => $blocked,
            'checked_at' => now()->toIso8601String(),
            'device' => $device->device_name,
            'checks' => $checks,
        ];
    }

    /** ECDSA P-256 / SHA-256 signature (DER, base64) over the challenge, against a base64 X.509 public key. */
    public static function verify(string $publicKeyBase64, string $challenge, string $signatureBase64): bool
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(preg_replace('/\s+/', '', $publicKeyBase64), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = @openssl_pkey_get_public($pem);
        $sig = base64_decode($signatureBase64, true);
        if ($key === false || $sig === false) {
            return false;
        }

        return @openssl_verify($challenge, $sig, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Ask Google to open the integrity token. ok = genuine app + sound device; null = Google could
     * not be asked (not set up / refused), which never counts against the phone.
     *
     * @return array{ok: ?bool, app?: ?string, device?: array, licence?: ?string, error?: string}
     */
    public function decodeIntegrity(string $token, string $expectedNonce): array
    {
        if (! self::integrityConfigured()) {
            return ['ok' => null, 'error' => 'Play Integrity is not set up on the server.'];
        }
        $package = (string) config('services.google_play.package');
        try {
            $res = Http::withOptions(['verify' => app_ca()])
                ->withToken(app(PlayReviews::class)->accessToken('https://www.googleapis.com/auth/playintegrity'))
                ->timeout(20)
                ->post("https://playintegrity.googleapis.com/v1/{$package}:decodeIntegrityToken", ['integrity_token' => $token]);
            if ($res->failed()) {
                return ['ok' => null, 'error' => mb_substr((string) ($res->json('error.message') ?: 'HTTP ' . $res->status()), 0, 200)];
            }
            $p = (array) $res->json('tokenPayloadExternal');
        } catch (\Throwable $e) {
            return ['ok' => null, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }

        $app = $p['appIntegrity']['appRecognitionVerdict'] ?? null;
        $device = (array) ($p['deviceIntegrity']['deviceRecognitionVerdict'] ?? []);
        $nonceOk = hash_equals($expectedNonce, rtrim((string) ($p['requestDetails']['nonce'] ?? ''), '='));
        $packageOk = ($p['requestDetails']['requestPackageName'] ?? null) === $package;

        return [
            'ok' => $nonceOk && $packageOk && $app === 'PLAY_RECOGNIZED' && in_array('MEETS_DEVICE_INTEGRITY', $device, true),
            'app' => $app,
            'device' => $device,
            'licence' => $p['accountDetails']['appLicensingVerdict'] ?? null,
            'nonce_ok' => $nonceOk,
        ];
    }

    public static function integrityDetail(?array $i): string
    {
        if (! $i) {
            return 'Not checked yet';
        }
        if (($i['ok'] ?? null) === true) {
            return 'Genuine app on a sound phone';
        }
        if (($i['ok'] ?? null) === null) {
            return 'Could not be checked' . (! empty($i['error']) ? ' — ' . $i['error'] : '');
        }

        return match (true) {
            ($i['nonce_ok'] ?? true) === false => 'The answer did not belong to this check',
            ($i['app'] ?? null) !== 'PLAY_RECOGNIZED' => 'This copy of the app was not installed from the Play Store',
            default => 'This phone does not pass Google\'s device check (rooted or modified)',
        };
    }
}
