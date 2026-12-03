<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\EnforceMinAppVersion;
use App\Models\Member;
use App\Models\Rank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Board 2026-12-03: apps older than the minimum Head Office sets are signed out and told to update. */
class MinAppVersionTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $rank = Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Distributor'], 'depth' => 0, 'is_active' => true]);
        $member = Member::forceCreate(['member_code' => 'MV1', 'name' => 'Old Phone', 'phone' => '9000000701',
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank->id]);
        $this->token = $member->createToken('android')->plainTextToken;
    }

    protected function me(array $headers = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token] + $headers)->getJson('/api/v1/me');
    }

    public function test_no_minimum_means_every_version_works(): void
    {
        $this->assertNull(EnforceMinAppVersion::minimum());
        $this->me()->assertOk();                                   // an old build that names no version
    }

    public function test_older_and_unnamed_versions_are_refused_and_newer_ones_pass(): void
    {
        EnforceMinAppVersion::setMinimum('3.11.17');

        // an old build sends no version at all: signed out (401) with the update message
        $this->me()->assertStatus(401)->assertJsonPath('update_required', true)->assertJsonPath('min_version', '3.11.17');
        $this->flushHeaders();
        $this->me(['X-App-Version' => '3.11.16'])->assertStatus(401)->assertJsonPath('message', EnforceMinAppVersion::MESSAGE);
        $this->flushHeaders();
        $this->me(['X-App-Version' => '3.11.17'])->assertOk();
        $this->flushHeaders();
        $this->me(['X-App-Version' => '3.12.0'])->assertOk();
        $this->flushHeaders();
        $this->me(['X-App-Version' => '3.9.99'])->assertStatus(401);   // compared as versions, not as text
        $this->flushHeaders();

        // it cannot sign in again either
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '9000000701'])->assertStatus(401)->assertJsonPath('update_required', true);
        $this->postJson('/api/v1/phone/missed-call/start', ['phone' => '9000000701'])->assertStatus(401);

        // public reads and the website stay open
        $this->getJson('/api/v1/testimonials')->assertOk();

        // removing the minimum switches the gate off
        EnforceMinAppVersion::setMinimum(null);
        $this->me()->assertOk();
    }

    public function test_a_badly_written_minimum_is_refused(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        EnforceMinAppVersion::setMinimum('latest');
    }
}
