<?php

namespace App\Services\Phone;

use App\Models\Device;
use App\Models\Member;
use App\Models\PhoneSignal;
use App\Models\PhoneVerification;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Number verification without any OTP (board 2026-11-02): the member proves a number by
 * reaching OUR number from it.
 *
 *   start()    the app asks to verify a number → a pending row with the number to dial
 *   signal()   an L-BOX Pro reports a missed call or an SMS on its SIM (board 2026-11-28:
 *              missed call is the main route, SMS the fallback when the line is busy)
 *   webhook()  Exotel's Passthru applet reports an incoming call (the earlier provider)
 *   status()   the app polls until verified / expired
 *
 * Either way the latest pending row for the sender's number, inside its window, becomes verified.
 * Numbers are compared on their last 10 digits (Indian subscriber number), so "+91…", "0…" and
 * bare 10-digit forms all match. Nothing is sent to the user: the call is theirs, cut unanswered,
 * so it costs them nothing.
 *
 * Provider: the L-BOX SIM when PHONE_VERIFY_LBOX_NUMBER is set, else the Exotel virtual number.
 */
class MissedCallVerification
{
    public static function digits(?string $phone): string
    {
        $d = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return strlen($d) > 10 ? substr($d, -10) : $d;
    }

    /** The number of the L-BOX SIM members call / text, or '' when that route is off. */
    public static function lboxNumber(): string
    {
        return self::digits(config('services.phone_verify.lbox_number'));
    }

    public static function exotelConfigured(): bool
    {
        $c = config('services.exotel');

        return filled($c['sid'] ?? null) && filled($c['api_key'] ?? null) && filled($c['api_token'] ?? null) && filled($c['virtual_number'] ?? null);
    }

    public static function configured(): bool
    {
        return strlen(self::lboxNumber()) === 10 || self::exotelConfigured();
    }

    /** Begin a verification for a registered distributor number. */
    public function start(string $phone, string $purpose = 'registration', ?string $deviceUid = null, ?string $ip = null): PhoneVerification
    {
        abort_unless(self::configured(), 503, 'Phone verification is not set up yet.');
        $digits = self::digits($phone);
        abort_unless(strlen($digits) === 10, 422, 'Enter the 10-digit mobile number.');
        // Whoever can sign in with a code can sign in this way (user 2026-12-03: a distributor's
        // number fell back to the code screen): any distributor of that number, an active one first.
        $member = Member::where('phone', 'like', '%' . $digits)
            ->orderByRaw("case when status = 'active' then 0 else 1 end")->orderBy('id')->first();
        abort_unless($member, 422, 'This number is not registered with Lord Jeweller. Contact your dealer.');

        // one open attempt per PHONE (device): reuse it while it is still valid. Another device
        // asking for the same number gets its own attempt, with its own code and secret
        // (board 2026-12-02) — it must never learn the first one's.
        $open = PhoneVerification::where('phone', $digits)->where('status', PhoneVerification::STATUS_PENDING)
            ->where('expires_at', '>', now())->whereNotNull('secret')
            ->when($deviceUid, fn ($q) => $q->where('device_uid', $deviceUid), fn ($q) => $q->whereNull('device_uid'))
            ->latest('id')->first();
        if ($open) {
            return $open;
        }

        $lbox = self::lboxNumber();
        $useLbox = strlen($lbox) === 10;

        return PhoneVerification::create([
            'phone' => $digits, 'purpose' => $purpose, 'member_id' => $member->id, 'device_uid' => $deviceUid,
            'provider' => $useLbox ? 'lbox' : 'exotel',
            'dial_number' => $useLbox ? $lbox : (string) config('services.exotel.virtual_number'),
            'status' => PhoneVerification::STATUS_PENDING,
            'expires_at' => now()->addMinutes((int) config('services.exotel.verification_minutes', 10)),
            'client_ip' => $ip,
            // the code the app pre-fills in the fallback SMS; the secret only this phone holds
            'sms_code' => (string) random_int(100000, 999999),
            'secret' => \Illuminate\Support\Str::random(48),
        ]);
    }

    protected static function smsOnlyKey(string $phone): string
    {
        return 'phone-verify:sms-only:' . $phone;
    }

    /** Two phones tried this number at once: only the coded SMS can tell them apart. */
    public static function smsOnly(string $phone): bool
    {
        return (bool) \Illuminate\Support\Facades\Cache::get(self::smsOnlyKey(self::digits($phone)));
    }

    /** The text the app pre-fills for the fallback SMS: "LORD 482913". */
    public static function smsBody(PhoneVerification $row): ?string
    {
        return filled($row->sms_code) ? 'LORD ' . $row->sms_code : null;
    }

    /**
     * An L-BOX reports a missed call or an SMS that reached its SIM. Always stored in
     * phone_signals; verifies the pending attempt for that sender when there is one.
     */
    public function signal(?Device $device, string $type, string $sender, ?string $text = null, ?string $sentAt = null): PhoneSignal
    {
        $phone = self::digits($sender);
        // a subscriber number: 10 digits starting 6-9, from a sender that is a plain number
        $usable = strlen($phone) === 10 && preg_match('/^[6-9]/', $phone) === 1
            && preg_match('/^\+?\d{10,13}$/', trim($sender)) === 1;
        $body = $type === PhoneSignal::TYPE_SMS ? self::decodeSms($text) : null;
        $sent = $type === PhoneSignal::TYPE_SMS ? self::smsTime($sentAt) : null;
        $sender = mb_substr(trim($sender), 0, 40);

        // The box deletes a message only after our 2xx. If that reply is lost on a weak cell it
        // reports the same message again — the network's timestamp tells the two apart from a
        // genuine second text.
        if ($sent) {
            $seen = PhoneSignal::where('type', $type)->where('sender', $sender)->where('sent_at', $sent)
                ->where('device_id', $device?->id)->first();
            if ($seen && $seen->body === $body) {
                return $seen;
            }
        }

        $row = $usable ? $this->verify($phone, 'lbox', null, [
            'type' => $type, 'device' => $device?->serial_no,
        ], $sent, $type === PhoneSignal::TYPE_SMS ? (string) $body : null) : null;

        return PhoneSignal::create([
            'device_id' => $device?->id,
            'type' => $type,
            'sender' => $sender,
            'phone' => $usable ? $phone : null,
            'body' => $body,
            'sent_at' => $sent,
            'result' => ! $usable ? PhoneSignal::RESULT_IGNORED : ($row ? PhoneSignal::RESULT_VERIFIED : PhoneSignal::RESULT_UNMATCHED),
            'phone_verification_id' => $row?->id,
            'member_id' => $row?->member_id ?? ($usable ? Member::where('phone', 'like', '%' . $phone)->value('id') : null),
        ]);
    }

    /**
     * Exotel Passthru parameters (GET): CallSid, CallFrom, CallTo, Direction, Created, … — only the
     * caller matters. Returns the verified row, or null when no pending attempt matches (logged).
     */
    public function webhook(array $params): ?PhoneVerification
    {
        $caller = self::digits($params['CallFrom'] ?? $params['From'] ?? $params['caller'] ?? null);
        $sid = (string) ($params['CallSid'] ?? '');
        if (strlen($caller) !== 10) {
            ActivityLogger::log('communication', 'missed_call_ignored', 'Exotel call without a usable caller number', ['channel' => 'exotel', 'status' => 'failed', 'details' => ['params' => array_intersect_key($params, array_flip(['CallSid', 'CallTo', 'Direction', 'Created']))]]);

            return null;
        }
        if ($sid !== '' && PhoneVerification::where('call_sid', $sid)->exists()) {
            return PhoneVerification::where('call_sid', $sid)->first();   // Exotel retried the webhook
        }

        return $this->verify($caller, 'exotel', $sid ?: null);
    }

    /**
     * Mark the latest attempt for this 10-digit number verified; null (logged) when none.
     *
     * $at = when the member acted. A call is reported at once, so that is now. An SMS carries the
     * network's send time and may be delivered late (a rush queues at the network), so it is judged
     * by that time: sent inside the attempt's window — after it was started, before it ran out — it
     * counts, even if the attempt has been marked expired in the meantime.
     */
    protected function verify(string $caller, string $channel, ?string $sid = null, array $details = [], ?Carbon $at = null, ?string $smsText = null): ?PhoneVerification
    {
        $isSms = ($details['type'] ?? 'call') === PhoneSignal::TYPE_SMS;
        $how = $isSms ? 'SMS' : 'missed call';
        $query = PhoneVerification::where('phone', $caller);
        // An SMS must carry the code of the attempt it answers (board 2026-12-02): it verifies
        // THAT attempt and no other. A text without a known code verifies nothing.
        if ($isSms) {
            preg_match_all('/\d{6}/', (string) $smsText, $m);
            $query->whereNotNull('sms_code')->whereIn('sms_code', $m[0] ?: ['-']);
        }
        if ($at) {
            $query->whereIn('status', [PhoneVerification::STATUS_PENDING, PhoneVerification::STATUS_EXPIRED])
                ->where('created_at', '<=', $at->copy()->addMinutes(2))   // clocks differ a little
                ->where('expires_at', '>', $at);
        } else {
            $query->where('status', PhoneVerification::STATUS_PENDING)->where('expires_at', '>', now());
        }
        // A missed call carries no code, so it cannot say WHICH phone it answers. When two phones
        // have an attempt open for the number, the call signs in neither (user 2026-12-02: no
        // Head Office approval of devices — so the doubt is settled by the coded SMS, which names
        // its own attempt). Both phones are told to send the SMS.
        if (! $isSms && (clone $query)->distinct()->count('device_uid') + ((clone $query)->whereNull('device_uid')->exists() ? 1 : 0) > 1) {
            \Illuminate\Support\Facades\Cache::put(self::smsOnlyKey($caller), true, now()->addMinutes(15));
            ActivityLogger::log('communication', 'missed_call_ambiguous',
                'Missed call from ' . ActivityLogger::phone($caller) . ' while two phones were verifying that number — SMS with the code required',
                ['channel' => $channel, 'status' => 'failed', 'member' => Member::where('phone', 'like', '%' . $caller)->value('id'), 'details' => $details]);

            return null;
        }
        $row = $query->latest('id')->first();
        if (! $row) {
            ActivityLogger::log('communication', 'missed_call_unmatched',
                ucfirst($how) . ' from ' . ActivityLogger::phone($caller) . ' — no pending verification for that number',
                ['channel' => $channel, 'status' => 'failed', 'member' => Member::where('phone', 'like', '%' . $caller)->value('id'), 'details' => $details + ['call_sid' => $sid]]);

            return null;
        }

        $row->forceFill(['status' => PhoneVerification::STATUS_VERIFIED, 'caller' => $caller, 'call_sid' => $sid, 'verified_at' => now(),
            'verified_by' => $isSms ? 'sms' : 'call'])->save();
        // the number is proved: whatever else was open for it ends here
        PhoneVerification::where('phone', $caller)->where('status', PhoneVerification::STATUS_PENDING)->where('id', '<>', $row->id)
            ->update(['status' => PhoneVerification::STATUS_FAILED]);
        \Illuminate\Support\Facades\Cache::forget(self::smsOnlyKey($caller));
        ActivityLogger::log('communication', 'missed_call_verified',
            'Number ' . ActivityLogger::phone($caller) . ' verified by ' . $how . ' (' . $row->purpose . ')',
            ['channel' => $channel, 'status' => 'ok', 'member' => $row->member_id, 'subject' => $row, 'details' => $details + ['purpose' => $row->purpose, 'device_uid' => $row->device_uid, 'call_sid' => $sid]]);

        return $row;
    }

    /**
     * SMS text as the SIM7600 hands it over in text mode: plain for a GSM-alphabet message, a run
     * of 4-hex-digit UCS-2 units for anything else (Tamil, emoji). Decode the second kind.
     */
    public static function decodeSms(?string $text): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }
        $hex = preg_replace('/\s+/', '', $text);
        if (strlen($hex) >= 8 && strlen($hex) % 4 === 0 && ctype_xdigit($hex)) {
            $decoded = @mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16BE');
            if (is_string($decoded) && $decoded !== '' && mb_check_encoding($decoded, 'UTF-8')) {
                $text = $decoded;
            }
        }

        return mb_substr($text, 0, 500);
    }

    /**
     * The network's timestamp on an SMS as the SIM7600 prints it: "yy/MM/dd,hh:mm:ss±zz", local
     * time with zz = quarter-hours from GMT. Null when it is missing, unreadable, in the future or
     * older than a day — the message is then judged by its arrival like a call.
     */
    public static function smsTime(?string $stamp): ?Carbon
    {
        if (! preg_match('#^(\d\d/\d\d/\d\d,\d\d:\d\d:\d\d)([+-]\d{1,2})?$#', trim((string) $stamp), $m)) {
            return null;
        }
        $minutes = isset($m[2]) ? (int) $m[2] * 15 : (int) (now()->getOffset() / 60);
        try {
            $at = Carbon::createFromFormat('y/m/d,H:i:s', $m[1], sprintf('%+03d:%02d', intdiv($minutes, 60), abs($minutes) % 60));
        } catch (\Throwable) {
            return null;
        }
        $at = $at->setTimezone(config('app.timezone'));

        return $at->isAfter(now()->addMinutes(5)) || $at->isBefore(now()->subDay()) ? null : $at;
    }

    /** Current state for the app's polling; marks an overdue attempt expired. */
    public function status(PhoneVerification $row): PhoneVerification
    {
        if ($row->status === PhoneVerification::STATUS_PENDING && $row->expires_at->isPast()) {
            $row->forceFill(['status' => PhoneVerification::STATUS_EXPIRED])->save();
        }

        return $row;
    }

    /** Exotel account check: lists the Exophones on the account (used by exotel:check). */
    public function exophones(): array
    {
        $c = config('services.exotel');
        $res = Http::withBasicAuth((string) $c['api_key'], (string) $c['api_token'])
            ->withOptions(['verify' => app_ca()])
            ->timeout(15)
            ->get(sprintf('https://%s/v1/Accounts/%s/IncomingPhoneNumbers.json', $c['subdomain'] ?: 'api.exotel.com', $c['sid']));
        abort_unless($res->successful(), 502, 'Exotel answered ' . $res->status() . ': ' . mb_substr($res->body(), 0, 200));

        return collect($res->json('IncomingPhoneNumbers') ?? [])
            ->map(fn ($n) => $n['IncomingPhoneNumber'] ?? $n)
            ->map(fn ($n) => ['number' => $n['PhoneNumber'] ?? null, 'friendly' => $n['FriendlyName'] ?? null, 'sid' => $n['Sid'] ?? null])
            ->all();
    }
}
