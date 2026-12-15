<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberContract;
use App\Models\MemberWallet;
use App\Models\Plan;
use App\Models\Rank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Board 2026-12-02 (growth batch): saving goals on the Digi Market purse, and the maturity reminders. */
class GrowthBatch20261202Test extends TestCase
{
    use RefreshDatabase;

    protected Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $rank = Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Distributor'], 'depth' => 0, 'is_active' => true]);
        $this->member = Member::forceCreate(['member_code' => 'GB1', 'name' => 'Saver', 'phone' => '9000000901',
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank->id]);
        // DG rate = live rate + 3 % GST (board 2026-12-15): this live rate gives a round ₹10,000 a gram
        LiveRate::create(['country' => 'IN', 'gold' => 9708.74, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);
    }

    public function test_a_goal_says_what_to_put_aside_each_day_and_closes_itself_when_reached(): void
    {
        Sanctum::actingAs($this->member, ['*']);
        MemberWallet::create(['member_id' => $this->member->id, 'digi_gold_grams' => 10]);

        // 40 g by a date 300 days away, 10 g held: 30 g × ₹10,000 ÷ 300 days = ₹1,000 a day
        $goal = $this->postJson('/api/v1/digimarket/goals', ['title' => 'Wedding', 'metal' => 'gold', 'target_grams' => 40,
            'target_date' => now()->addDays(300)->toDateString()])->assertCreated()->json('goal');
        $this->assertEquals(30.0, $goal['left_grams']);
        $this->assertSame(25, $goal['progress_pct']);
        $this->assertSame(1000, $goal['daily_amount']);
        $this->assertSame(1000, $goal['autopay_amount']);
        $this->assertTrue($goal['autopay_covers']);

        // one goal a metal; a target already held is refused; a past date is refused
        $this->postJson('/api/v1/digimarket/goals', ['title' => 'Second', 'metal' => 'gold', 'target_grams' => 50,
            'target_date' => now()->addDays(30)->toDateString()])->assertStatus(422);
        $this->postJson('/api/v1/digimarket/goals', ['title' => 'Past', 'metal' => 'silver', 'target_grams' => 50,
            'target_date' => now()->subDay()->toDateString()])->assertStatus(422);

        // the purse reaches the target → achieved, told once
        MemberWallet::where('member_id', $this->member->id)->update(['digi_gold_grams' => 40]);
        $this->getJson('/api/v1/digimarket/goals')->assertOk()->assertJsonPath('data.0.status', 'achieved')->assertJsonPath('data.0.progress_pct', 100);
        $this->getJson('/api/v1/digimarket/goals')->assertOk();
        $this->assertSame(1, $this->member->notifications()->count());
    }

    public function test_a_goal_too_large_for_a_daily_autopay_says_so_and_can_be_closed(): void
    {
        Sanctum::actingAs($this->member, ['*']);
        // 100 g in 10 days = ₹1,00,000 a day — more than a UPI mandate carries
        $goal = $this->postJson('/api/v1/digimarket/goals', ['title' => 'Big', 'metal' => 'gold', 'target_grams' => 100,
            'target_date' => now()->addDays(10)->toDateString()])->assertCreated()->json('goal');
        $this->assertSame(100000, $goal['daily_amount']);
        $this->assertFalse($goal['autopay_covers']);

        $this->deleteJson('/api/v1/digimarket/goals/' . $goal['id'])->assertOk();
        $this->getJson('/api/v1/digimarket/goals')->assertJsonPath('data.0.status', 'closed');
        $this->assertEquals(0.0, (float) (MemberWallet::find($this->member->id)?->digi_gold_grams ?? 0));   // nothing is moved by a goal
    }

    public function test_maturity_reminder_is_sent_once_seven_days_and_one_day_before(): void
    {
        $branch = Branch::create(['name' => 'B', 'country' => 'IN', 'level' => 'taluka', 'is_active' => true]);
        $plan = Plan::create(['code' => 'G5', 'name' => ['en' => 'Retailer'], 'plan_type' => 1, 'type' => 'bond',
            'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $contract = fn (string $no, $end, string $status = 'active') => MemberContract::forceCreate(['contract_no' => $no, 'member_id' => $this->member->id,
            'plan_id' => $plan->id, 'branch_id' => $branch->id, 'amount' => 100000, 'start_date' => now()->subYear(), 'end_date' => $end, 'status' => $status]);
        $contract('C-7', now()->addDays(7));
        $contract('C-1', now()->addDay());
        $contract('C-30', now()->addDays(30));
        $contract('C-X', now()->addDays(7), 'cancelled');

        $this->artisan('notify:contract-reminders --dry-run')->assertSuccessful();
        $this->assertSame(0, DB::table('reminder_log')->count());   // a dry run sends and records nothing

        $this->artisan('notify:contract-reminders')->assertSuccessful();
        $this->artisan('notify:contract-reminders')->assertSuccessful();   // the same day again: nothing new
        $this->assertSame(2, DB::table('reminder_log')->count());
        $titles = $this->member->notifications()->get()->map(fn ($n) => $n->data['title'] ?? '')->sort()->values()->all();
        $this->assertSame(['Your contract matures in 7 days', 'Your contract matures tomorrow'], $titles);
    }
}
