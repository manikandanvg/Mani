<?php

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The L-BOX Pro on 4G talks through the SIM7600's own HTTP stack: no Accept
 * header, and no support for chunked replies. Every device reply must therefore
 * be JSON with an explicit Content-Length (see DeviceApiResponse).
 */
class LboxModemHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_token_gets_a_401_with_a_length_even_without_an_accept_header(): void
    {
        $res = $this->call('POST', '/api/device/v1/heartbeat', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer 1|bogus']);

        $res->assertStatus(401);
        $this->assertSame((string) strlen($res->getContent()), $res->headers->get('Content-Length'));
    }

    public function test_pairing_reply_carries_the_token_with_a_content_length(): void
    {
        $branch = Branch::create(['name' => 'Head Office', 'country' => 'IN', 'is_active' => true]);
        $device = Device::create(['name' => 'Pro', 'serial_no' => 'LJBOX1', 'board_type' => 'pro', 'branch_id' => $branch->id, 'status' => 'provisioned']);
        $device->forceFill(['pairing_code' => 'ABCD1234'])->save();

        $res = $this->call('POST', '/api/device/v1/register', ['serial_no' => 'LJBOX1', 'pairing_code' => 'ABCD1234']);

        $res->assertStatus(201);
        $this->assertNotEmpty($res->json('token'));
        $this->assertSame((string) strlen($res->getContent()), $res->headers->get('Content-Length'));
    }
}
