<?php

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Device;
use App\Models\Member;
use App\Models\PhoneSignal;
use App\Models\PhoneVerification;
use App\Models\Rank;
use App\Services\Phone\MissedCallVerification;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Board 2026-11-28: the L-BOX Pro's SIM replaces Exotel. A member proves a number by a missed
 * call to the box (main route) or an SMS to it (fallback when the line is busy); the box reports
 * the sender, the server verifies the pending attempt and keeps every call / SMS in phone_signals.
 */
class LboxPhoneSignalTest extends TestCase
{
    use RefreshDatabase;

    protected Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['services.phone_verify.lbox_number' => '+91 93444 74614']);
        Member::create(['member_code' => 'LJW900', 'name' => 'Murugan', 'phone' => '9876543210', 'joined_on' => now(), 'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::where('depth', 0)->value('id')]);
        $branch = Branch::create(['name' => 'Head Office Box', 'country' => 'IN', 'is_active' => true]);
        $this->device = Device::create(['name' => 'Pro', 'serial_no' => 'LJBOX1', 'board_type' => 'pro', 'branch_id' => $branch->id, 'status' => 'active']);
        Sanctum::actingAs($this->device, ['device']);
    }

    protected function start(): array
    {
        return $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9876543210'])->assertOk()->json();
    }

    public function test_the_app_is_shown_the_box_number_for_both_call_and_sms(): void
    {
        $start = $this->start();

        $this->assertSame('9344474614', $start['dial_number']);
        $this->assertSame('9344474614', $start['sms_number']);
        $this->assertSame('lbox', PhoneVerification::find($start['id'])->provider);
        $this->assertStringContainsString('SMS', $start['instruction']);
    }

    public function test_a_missed_call_reported_by_the_box_verifies_the_number_and_is_registered(): void
    {
        $start = $this->start();
        $id = $start['id'];

        $this->postJson('/api/device/v1/phone-signal', ['type' => 'call', 'from' => '+919876543210'])
            ->assertCreated()->assertJsonPath('result', 'verified');

        $this->assertSame(PhoneVerification::STATUS_VERIFIED, PhoneVerification::find($id)->status);
        $signal = PhoneSignal::sole();
        $this->assertSame(['call', '9876543210', $this->device->id, $id], [$signal->type, $signal->phone, $signal->device_id, $signal->phone_verification_id]);
        $this->getJson('/api/v1/phone/missed-call/' . $id . '?phone=9876543210')->assertOk()->assertJsonPath('status', 'verified');
    }

    public function test_an_sms_verifies_the_same_way_and_its_text_is_kept(): void
    {
        $start = $this->start();
        $id = $start['id'];

        $this->postJson('/api/device/v1/phone-signal', ['type' => 'sms', 'from' => '+919876543210', 'text' => $start['sms_body']])
            ->assertCreated()->assertJsonPath('result', 'verified');

        $this->assertSame(PhoneVerification::STATUS_VERIFIED, PhoneVerification::find($id)->status);
        $this->assertSame($start['sms_body'], PhoneSignal::sole()->body);
    }

    /** Board 2026-12-02: the SMS must carry the code of the attempt — any other text verifies nothing. */
    public function test_an_sms_without_the_attempts_code_verifies_nothing(): void
    {
        $start = $this->start();

        $this->postJson('/api/device/v1/phone-signal', ['type' => 'sms', 'from' => '+919876543210', 'text' => 'Hi'])
            ->assertCreated()->assertJsonPath('result', 'unmatched');
        $this->postJson('/api/device/v1/phone-signal', ['type' => 'sms', 'from' => '+919876543210', 'text' => 'LORD 000000'])
            ->assertCreated()->assertJsonPath('result', 'unmatched');

        $this->assertSame(PhoneVerification::STATUS_PENDING, PhoneVerification::find($start['id'])->status);
    }

    public function test_a_call_with_nothing_pending_is_still_registered_as_unmatched(): void
    {
        $this->postJson('/api/device/v1/phone-signal', ['type' => 'call', 'from' => '+917904576982'])
            ->assertCreated()->assertJsonPath('result', 'unmatched');

        $this->assertSame('7904576982', PhoneSignal::sole()->phone);
        $this->assertSame(0, PhoneVerification::count());
    }

    public function test_an_operator_sender_is_ignored_and_never_verifies_anything(): void
    {
        $start = $this->start();
        $id = $start['id'];

        // "JT-JIOINF-S" as the SIM7600 prints an alphanumeric sender: a run of character codes
        $this->postJson('/api/device/v1/phone-signal', ['type' => 'sms', 'from' => '7484457473797378704583', 'text' => 'offer'])
            ->assertCreated()->assertJsonPath('result', 'ignored');

        $this->assertNull(PhoneSignal::sole()->phone);
        $this->assertSame(PhoneVerification::STATUS_PENDING, PhoneVerification::find($id)->status);
    }

    public function test_a_tamil_sms_arriving_as_ucs2_hex_is_stored_as_text(): void
    {
        $this->assertSame('வணக்கம்', MissedCallVerification::decodeSms(strtoupper(bin2hex(mb_convert_encoding('வணக்கம்', 'UTF-16BE', 'UTF-8')))));
        $this->assertSame('Hi', MissedCallVerification::decodeSms('Hi'));
        $this->assertSame('1234', MissedCallVerification::decodeSms('1234'));   // a short code is not hex text
    }

    /** The network's stamp as the modem prints it: local time, zone in quarter-hours (+22 = IST). */
    protected function stamp(\DateTimeInterface $at): string
    {
        return \Illuminate\Support\Carbon::instance($at)->setTimezone('Asia/Kolkata')->format('y/m/d,H:i:s') . '+22';
    }

    public function test_a_batch_reports_calls_and_texts_together(): void
    {
        $start = $this->start();
        $id = $start['id'];

        $this->postJson('/api/device/v1/phone-signals', ['items' => [
            ['type' => 'call', 'from' => '+917904576982'],
            ['type' => 'sms', 'from' => '+919876543210', 'text' => $start['sms_body'], 'sent_at' => $this->stamp(now())],
            ['type' => 'sms', 'from' => '7484457473797378704583', 'text' => 'offer'],
        ]])->assertCreated()->assertJsonPath('stored', 3)->assertJsonPath('verified', 1);

        $this->assertSame(['unmatched', 'verified', 'ignored'], PhoneSignal::orderBy('id')->pluck('result')->all());
        $this->assertSame(PhoneVerification::STATUS_VERIFIED, PhoneVerification::find($id)->status);
    }

    public function test_an_sms_sent_in_time_but_delivered_late_still_verifies(): void
    {
        $start = $this->start();
        $id = $start['id'];
        $sentAt = now()->addMinutes(3);          // texted three minutes into the window…

        $this->travel(25)->minutes();            // …but a rush held it at the network for 22 more
        $this->getJson('/api/v1/phone/missed-call/' . $id . '?phone=9876543210')->assertJsonPath('status', 'expired');

        $this->postJson('/api/device/v1/phone-signals', ['items' => [
            ['type' => 'sms', 'from' => '+919876543210', 'text' => $start['sms_body'], 'sent_at' => $this->stamp($sentAt)],
        ]])->assertCreated()->assertJsonPath('verified', 1);

        $this->getJson('/api/v1/phone/missed-call/' . $id . '?phone=9876543210')->assertJsonPath('status', 'verified');
    }

    public function test_an_sms_sent_after_the_window_closed_does_not_verify(): void
    {
        $start = $this->start();
        $id = $start['id'];
        $this->travel(25)->minutes();

        $this->postJson('/api/device/v1/phone-signals', ['items' => [
            ['type' => 'sms', 'from' => '+919876543210', 'text' => $start['sms_body'], 'sent_at' => $this->stamp(now())],
        ]])->assertCreated()->assertJsonPath('verified', 0);

        $this->assertNotSame(PhoneVerification::STATUS_VERIFIED, PhoneVerification::find($id)->status);
    }

    public function test_an_sms_sent_before_the_attempt_started_does_not_verify(): void
    {
        $old = $this->stamp(now()->subMinutes(30));
        $start = $this->start();
        $id = $start['id'];

        $this->postJson('/api/device/v1/phone-signals', ['items' => [
            ['type' => 'sms', 'from' => '+919876543210', 'text' => $start['sms_body'], 'sent_at' => $old],
        ]])->assertCreated()->assertJsonPath('verified', 0);

        $this->assertSame(PhoneVerification::STATUS_PENDING, PhoneVerification::find($id)->status);
    }

    public function test_the_same_sms_reported_twice_is_registered_once(): void
    {
        $item = ['type' => 'sms', 'from' => '+917904576982', 'text' => 'Hi', 'sent_at' => $this->stamp(now())];

        $this->postJson('/api/device/v1/phone-signals', ['items' => [$item]])->assertCreated();
        $this->postJson('/api/device/v1/phone-signals', ['items' => [$item]])->assertCreated();   // the first reply was lost

        $this->assertSame(1, PhoneSignal::count());
    }

    public function test_only_a_paired_box_may_report(): void
    {
        $this->app['auth']->forgetGuards();

        $this->call('POST', '/api/device/v1/phone-signal', ['type' => 'call', 'from' => '+919876543210'], [], [], ['HTTP_AUTHORIZATION' => 'Bearer 1|bogus'])
            ->assertStatus(401);
        $this->assertSame(0, PhoneSignal::count());
    }
}
