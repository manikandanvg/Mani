<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Member;
use App\Models\PhoneSignal;
use App\Models\PhoneVerification;
use App\Models\Rank;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Board 2026-11-02: no OTP. A distributor proves a number by a missed call from it to the Exotel
 * virtual number; Exotel's Passthru webhook reports the caller and the pending attempt is verified.
 */
class MissedCallVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        \App\Services\Activity\ActivityLogger::$enabled = true;
        config(['services.exotel' => ['sid' => 'lordicl1', 'api_key' => 'k', 'api_token' => 't', 'subdomain' => 'api.exotel.com',
            'virtual_number' => '04446312345', 'webhook_key' => 'hook-secret', 'verification_minutes' => 10]]);
        Member::create(['member_code' => 'LJW900', 'name' => 'Murugan', 'phone' => '9876543210', 'joined_on' => now(), 'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::where('depth', 0)->value('id')]);
    }

    public function test_a_registered_number_is_verified_by_its_missed_call_and_the_app_can_poll_it(): void
    {
        $start = $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '+91 98765 43210', 'device_uid' => 'dev-1'])->assertOk()
            ->assertJsonPath('status', 'pending')->assertJsonPath('dial_number', '04446312345')->json();
        $id = $start['id'];
        $this->assertSame('9876543210', PhoneVerification::find($id)->phone);

        // the same phone asking again reuses its open attempt
        $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9876543210', 'device_uid' => 'dev-1'])->assertOk()->assertJsonPath('id', $id);

        // polling needs the number too (ids are guessable)
        $this->getJson("/api/v1/phone/missed-call/{$id}")->assertNotFound();
        $this->getJson("/api/v1/phone/missed-call/{$id}?phone=9876543210")->assertOk()->assertJsonPath('status', 'pending');

        // Exotel reports the call (GET, as Passthru does); wrong key is refused
        $this->get('/webhooks/exotel/missed-call?key=wrong&CallFrom=09876543210&CallSid=abc')->assertForbidden();
        $this->get('/webhooks/exotel/missed-call?key=hook-secret&CallFrom=09876543210&CallTo=04446312345&CallSid=abc&Direction=incoming')
            ->assertOk()->assertSee('verified');

        $row = PhoneVerification::find($id);
        $this->assertSame('verified', $row->status);
        $this->assertSame('9876543210', $row->caller);
        $this->assertSame('abc', $row->call_sid);
        $this->assertSame('dev-1', $row->device_uid);
        $this->getJson("/api/v1/phone/missed-call/{$id}?phone=9876543210")->assertOk()->assertJsonPath('status', 'verified');
        $this->assertSame(1, ActivityLog::where('action', 'missed_call_verified')->count());

        // Exotel retrying the same call changes nothing; a call from a number nobody asked about is logged, not matched
        $this->get('/webhooks/exotel/missed-call?key=hook-secret&CallFrom=09876543210&CallSid=abc')->assertOk();
        $this->get('/webhooks/exotel/missed-call?key=hook-secret&CallFrom=09000000000&CallSid=zzz')->assertOk()->assertSee('ignored');
        $this->assertSame(1, PhoneVerification::count());
        $this->assertSame(1, ActivityLog::where('action', 'missed_call_unmatched')->count());
    }

    public function test_unregistered_numbers_expiry_and_missing_setup_are_refused(): void
    {
        $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9111111111'])->assertStatus(422);

        $row = app(\App\Services\Phone\MissedCallVerification::class)->start('9876543210');
        $row->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->get('/webhooks/exotel/missed-call?key=hook-secret&CallFrom=9876543210&CallSid=late')->assertOk()->assertSee('ignored');
        $this->getJson("/api/v1/phone/missed-call/{$row->id}?phone=9876543210")->assertOk()->assertJsonPath('status', 'expired');

        config(['services.exotel.virtual_number' => null]);
        $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9876543210'])->assertStatus(503);
    }

    /** Board 2026-12-02: OTP-less sign-in — a missed call to the L-BOX, or an SMS that carries the attempt's code. */
    public function test_otpless_sign_in_by_missed_call_then_by_coded_sms(): void
    {
        config(['services.phone_verify.lbox_number' => '9000011111']);
        $svc = app(\App\Services\Phone\MissedCallVerification::class);

        // ── missed call ──
        $a = $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9876543210', 'device_uid' => 'phone-A'])->assertOk()->json();
        $this->assertSame('9000011111', $a['dial_number']);
        $this->assertMatchesRegularExpression('/^LORD \d{6}$/', $a['sms_body']);
        $this->assertNotEmpty($a['secret']);
        // polling never repeats the secret
        $this->assertArrayNotHasKey('secret', $this->getJson("/api/v1/phone/missed-call/{$a['id']}?phone=9876543210")->json());

        $login = ['verification_id' => $a['id'], 'phone' => '9876543210', 'secret' => $a['secret'], 'device_name' => 'android'];
        $this->postJson('/api/v1/auth/phone/login', $login)->assertStatus(422);                              // not verified yet
        $this->postJson('/api/v1/auth/phone/login', ['secret' => 'guess'] + $login)->assertNotFound();      // the id alone signs nobody in

        $svc->signal(null, PhoneSignal::TYPE_CALL, '+919876543210');
        $res = $this->postJson('/api/v1/auth/phone/login', $login)->assertOk()->assertJsonPath('mode', 'distributor')->assertJsonPath('member.member_code', 'LJW900');
        $this->assertNotEmpty($res->json('token'));
        $this->postJson('/api/v1/auth/phone/login', $login)->assertStatus(422);                              // a verification signs in once

        // ── coded SMS, with a second phone trying the same number ──
        $mine = $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9876543210', 'device_uid' => 'phone-A'])->json();
        $other = $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9876543210', 'device_uid' => 'phone-B'])->json();
        $this->assertNotSame($mine['id'], $other['id']);
        $this->assertNotSame($mine['secret'], $other['secret']);

        $svc->signal(null, PhoneSignal::TYPE_SMS, '+919876543210', 'hello');                                 // no code: verifies nothing
        $this->assertSame('pending', PhoneVerification::find($mine['id'])->status);
        $svc->signal(null, PhoneSignal::TYPE_SMS, '+919999999999', $mine['sms_body']);                       // the code from another SIM: nothing
        $this->assertSame('pending', PhoneVerification::find($mine['id'])->status);

        $svc->signal(null, PhoneSignal::TYPE_SMS, '+919876543210', $mine['sms_body']);
        $this->assertSame('verified', PhoneVerification::find($mine['id'])->status);
        $this->assertSame('sms', PhoneVerification::find($mine['id'])->verified_by);
        $this->assertSame('failed', PhoneVerification::find($other['id'])->status);                          // the other phone's attempt ends

        $this->postJson('/api/v1/auth/phone/login', ['verification_id' => $other['id'], 'phone' => '9876543210', 'secret' => $other['secret']])->assertStatus(422);
        $this->postJson('/api/v1/auth/phone/login', ['verification_id' => $mine['id'], 'phone' => '9876543210', 'secret' => $mine['secret']])->assertOk();

        // the earlier phone's session ended with the new sign-in, and the distributor was told
        $this->assertSame(1, \App\Models\Member::where('member_code', 'LJW900')->first()->tokens()->count());
        $this->assertSame(1, \App\Models\Member::where('member_code', 'LJW900')->first()->notifications()->count());

        // two phones verifying one number: a missed call signs in NEITHER — the coded SMS decides
        $x = $svc->start('9876543210', 'registration', 'phone-X');   // (the public route is rate-limited)
        $y = $svc->start('9876543210', 'registration', 'phone-Y');
        $svc->signal(null, PhoneSignal::TYPE_CALL, '9876543210');
        $this->assertSame('pending', $x->fresh()->status);
        $this->assertSame('pending', $y->fresh()->status);
        $this->getJson("/api/v1/phone/missed-call/{$x->id}?phone=9876543210")->assertOk()->assertJsonPath('sms_only', true);
        $svc->signal(null, PhoneSignal::TYPE_SMS, '9876543210', 'LORD ' . $x->sms_code);
        $this->assertSame('verified', $x->fresh()->status);
        $this->assertSame('failed', $y->fresh()->status);

        // a single phone: the missed call is enough
        $z = $svc->start('9876543210', 'registration', 'phone-Z');
        $svc->signal(null, PhoneSignal::TYPE_CALL, '9876543210');
        $this->assertSame('verified', $z->fresh()->status);
    }
}
