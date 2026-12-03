<?php

namespace Tests\Feature\Api;

use App\Models\Member;
use App\Models\MobileDevice;
use App\Models\Rank;
use App\Services\DeviceTrustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Board 2026-12-03 — trusted device: the phone proves its Keystore key, screen lock and SIM on
 * every app open. A real P-256 key pair stands in for the phone's Keystore.
 */
class DeviceTrustTest extends TestCase
{
    use RefreshDatabase;

    protected Member $member;

    /** @var \OpenSSLAsymmetricKey */
    protected $key;

    protected string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        $rank = Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Distributor'], 'depth' => 0, 'is_active' => true]);
        $this->member = Member::forceCreate(['member_code' => 'DT1', 'name' => 'Phone Owner', 'phone' => '9000000601',
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank->id]);
        Sanctum::actingAs($this->member, ['*']);
        // no Google key in tests: the Google check is "could not be checked", never a failure
        config(['services.google_play.service_account_json' => null, 'services.google_play.uploaded_key_path' => sys_get_temp_dir() . '/no-such-key.json']);
        [$this->key, $this->publicKey] = $this->keyPair();
    }

    /** A P-256 key pair as the phone's Keystore makes it; the public half as base64 X.509. */
    protected function keyPair(): array
    {
        $conf = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        foreach ([getenv('OPENSSL_CONF') ?: null, 'C:/wamp64/bin/php/php8.2.29/extras/ssl/openssl.cnf', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf'] as $cnf) {
            if ($cnf && is_file($cnf)) {
                $conf['config'] = $cnf;
                break;
            }
        }
        $key = openssl_pkey_new($conf);
        if ($key === false) {
            $this->markTestSkipped('This PHP cannot make an EC key (no openssl.cnf).');
        }
        $pem = openssl_pkey_get_details($key)['key'];
        $der = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);

        return [$key, $der];
    }

    protected function sign($key, string $challenge): string
    {
        openssl_sign($challenge, $sig, $key, OPENSSL_ALGO_SHA256);

        return base64_encode($sig);
    }

    protected function check(array $over = [], $key = null, ?string $publicKey = null): \Illuminate\Testing\TestResponse
    {
        $c = $this->postJson('/api/v1/device-trust/challenge', ['device_uid' => 'phone-1'])->assertOk()->json();

        return $this->postJson('/api/v1/device-trust/report', $over + [
            'device_uid' => 'phone-1', 'challenge' => $c['challenge'],
            'public_key' => $publicKey ?? $this->publicKey, 'key_hardware' => true,
            'signature' => $this->sign($key ?? $this->key, $c['challenge']),
            'screen_lock' => true, 'sim_state' => 'match', 'device_name' => 'Redmi Note', 'app_version' => '3.11.17',
        ]);
    }

    public function test_a_sound_phone_enrols_its_key_and_passes_every_check(): void
    {
        $this->assertSame('report', DeviceTrustService::mode());   // the default stops nobody

        $res = $this->check()->assertOk()->assertJsonPath('ok', true)->assertJsonPath('blocked', false);
        $checks = collect($res->json('checks'))->keyBy('key');
        $this->assertTrue($checks['key']['ok']);
        $this->assertTrue($checks['lock']['ok']);
        $this->assertTrue($checks['sim']['ok']);
        $this->assertNull($checks['google']['ok']);                 // not set up: unknown, not a failure

        $device = MobileDevice::where('device_uid', 'phone-1')->sole();
        $this->assertSame($this->publicKey, $device->public_key);
        $this->assertTrue($device->trust_ok);
        $this->assertTrue($device->key_hardware);
        $this->assertArrayNotHasKey('public_key', $device->toArray());   // never sent out again

        $this->check()->assertJsonPath('ok', true);                 // every open after: the same key signs a new challenge
    }

    public function test_another_key_a_removed_lock_or_a_foreign_sim_fails_the_phone(): void
    {
        $this->check()->assertJsonPath('ok', true);

        // a copy of the session on another phone has another Keystore, so another key
        [$otherKey, $otherPublic] = $this->keyPair();
        $res = $this->check([], $otherKey, $otherPublic)->assertJsonPath('ok', false);
        $this->assertFalse(collect($res->json('checks'))->firstWhere('key', 'key')['ok']);
        $this->assertSame($this->publicKey, MobileDevice::sole()->public_key);   // the enrolled key is not replaced

        // the right key, but a signature that is not for this challenge
        $this->check(['signature' => $this->sign($this->key, 'something else')])->assertJsonPath('ok', false);

        $res = $this->check(['screen_lock' => false, 'sim_state' => 'mismatch'])->assertJsonPath('ok', false)->assertJsonPath('blocked', false);
        $this->assertStringContainsString('Screen lock', MobileDevice::sole()->trust_failed);
        $this->assertStringContainsString('SIM', MobileDevice::sole()->trust_failed);

        // a SIM that does not tell its number is "unknown" — it never fails the phone
        $this->check(['sim_state' => 'unknown'])->assertJsonPath('ok', true);
    }

    public function test_enforce_blocks_a_failing_phone_and_a_challenge_is_used_once(): void
    {
        DeviceTrustService::setMode('enforce');
        $this->check(['screen_lock' => false])->assertJsonPath('blocked', true)->assertJsonPath('mode', 'enforce');
        $this->check()->assertJsonPath('blocked', false);

        // the same challenge cannot be answered twice, and one made up is refused
        $c = $this->postJson('/api/v1/device-trust/challenge', ['device_uid' => 'phone-1'])->json('challenge');
        $body = ['device_uid' => 'phone-1', 'challenge' => $c, 'public_key' => $this->publicKey, 'signature' => $this->sign($this->key, $c), 'screen_lock' => true];
        $this->postJson('/api/v1/device-trust/report', $body)->assertOk();
        $this->postJson('/api/v1/device-trust/report', $body)->assertStatus(422);
        $this->postJson('/api/v1/device-trust/report', ['challenge' => 'made-up'] + $body)->assertStatus(422);

        DeviceTrustService::setMode('off');
        $this->postJson('/api/v1/device-trust/challenge', ['device_uid' => 'phone-1'])->assertJsonPath('mode', 'off')->assertJsonPath('want_integrity', false);
    }
}
