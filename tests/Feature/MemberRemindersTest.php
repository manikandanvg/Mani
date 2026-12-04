<?php

namespace Tests\Feature;

use App\Models\Bond;
use App\Models\CommissionLedger;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Rank;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Board 2026-12-04 — the timed pushes: birthday greeting, "EP fall down" (90 % of today's earning
 * potential used) and "your next TBP stage is near" (80 % or more done). Each is sent once.
 */
class MemberRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Distributor'], 'depth' => 0, 'is_active' => true]);
        Rank::create(['code' => 'TALUK_DIRECTOR', 'name' => ['en' => 'Taluk Admin'], 'depth' => 1, 'target_bv' => 50000, 'is_active' => true]);
    }

    protected function member(string $code, array $extra = []): Member
    {
        return Member::forceCreate(array_merge(['member_code' => $code, 'name' => 'Name ' . $code,
            'phone' => '9' . str_pad((string) ((int) Member::max('id') + 1), 9, '0', STR_PAD_LEFT),
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::where('code', 'MEMBER')->value('id')], $extra));
    }

    protected function pushes(string $like): int
    {
        return DB::table('notifications')->where('data', 'like', '%' . $like . '%')->count();
    }

    public function test_birthday_greeting_goes_once_a_year(): void
    {
        Carbon::setTestNow('2026-12-04 08:30:00');
        $this->member('BDAY', ['dob' => '1990-12-04']);
        $this->member('OTHER', ['dob' => '1990-12-05']);
        $this->member('GONE', ['dob' => '1985-12-04', 'status' => 'inactive']);

        $this->artisan('notify:birthdays --dry-run')->expectsOutputToContain('Would send — birthday greetings: 1')->assertSuccessful();
        $this->assertSame(0, $this->pushes('Happy birthday'));

        $this->artisan('notify:birthdays')->expectsOutputToContain('birthday greetings: 1')->assertSuccessful();
        $this->artisan('notify:birthdays')->expectsOutputToContain('birthday greetings: 0')->assertSuccessful();   // the daily cron as well: not twice
        $this->assertSame(1, $this->pushes('Happy birthday'));

        Carbon::setTestNow('2027-12-04 08:30:00');
        $this->artisan('notify:birthdays')->assertSuccessful();
        $this->assertSame(2, $this->pushes('Happy birthday'));

        // 1 January is the old data's placeholder date: only a KYC-verified distributor is greeted
        Carbon::setTestNow('2028-01-01 08:30:00');
        $this->member('PLACEHOLDER', ['dob' => '1980-01-01']);
        $real = $this->member('REALJAN1', ['dob' => '1980-01-01', 'aadhaar_verified' => true]);
        $this->artisan('notify:birthdays')->expectsOutputToContain('birthday greetings: 1')->assertSuccessful();
        $this->assertSame($real->id, (int) DB::table('notifications')->where('data', 'like', '%Happy birthday%')->latest('created_at')->orderByDesc('id')->value('notifiable_id'));
        Carbon::setTestNow();
    }

    public function test_ep_fall_down_is_told_at_ninety_per_cent_once_a_day(): void
    {
        $plan = Plan::create(['code' => 'PEP', 'name' => ['en' => 'EP Plan'], 'plan_type' => 1, 'type' => 'digital',
            'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $earn = fn (Member $m, float $amount) => CommissionLedger::create(['member_id' => $m->id, 'type' => 'IC', 'amount' => $amount,
            'status' => 'pending', 'earned_on' => now()->toDateString(), 'pay_via' => 'digi_transfer']);
        $bond = fn (Member $m, float $value) => Bond::create(['member_id' => $m->id, 'plan_id' => $plan->id, 'value' => $value, 'status' => 'active',
            'bond_date' => now()->toDateString(), 'invoice_no' => 'INV-' . $m->member_code]);

        $near = $this->member('NEAR');      // 9,200 of 10,000 earned today
        $bond($near, 10000);
        $earn($near, 9200);
        $far = $this->member('FAR');        // 5,000 of 10,000
        $bond($far, 10000);
        $earn($far, 5000);
        $none = $this->member('NOBOND');    // earns, but holds no contract that gives EP
        $earn($none, 100);

        $this->artisan('notify:ep-near')->expectsOutputToContain('90 % used: 1')->assertSuccessful();
        $row = DB::table('notifications')->where('data', 'like', '%almost used up%')->sole();
        $this->assertSame($near->id, (int) $row->notifiable_id);
        $this->assertStringContainsString('92 %', $row->data);
        $this->assertStringContainsString('800', $row->data);

        // more earned later the same day: not told again; the other one crosses 90 % and is told
        $earn($near, 800);
        $earn($far, 4500);
        $this->artisan('notify:ep-near')->expectsOutputToContain('90 % used: 1')->assertSuccessful();
        $this->assertSame(2, $this->pushes('earning potential'));
    }

    public function test_next_tbp_stage_is_told_only_when_eighty_per_cent_is_done(): void
    {
        Carbon::setTestNow('2026-12-04 10:00:00');
        // entry gate: own ₹50,000 + one direct at ₹50,000 = ₹1,00,000 asked in all
        $close = $this->member('CLOSE', ['unpure_bv' => 50000]);
        $this->member('CLOSE-D', ['upline_id' => $close->id, 'unpure_bv' => 32000]);   // 82 %: ₹18,000 to go
        $half = $this->member('HALF', ['unpure_bv' => 50000]);
        $this->member('HALF-D', ['upline_id' => $half->id, 'unpure_bv' => 5000]);      // 55 %

        $stage = app(\App\Services\NetworkService::class)->nextStage($close);
        $this->assertSame(82, $stage['progress_pct']);
        $this->assertEquals(100000.0, $stage['required_bv']);
        $this->assertEquals(18000.0, $stage['needed_bv']);

        $this->artisan('notify:tbp-near')->assertSuccessful();
        $rows = DB::table('notifications')->where('data', 'like', '%You are close to Taluk Admin%')->get();
        $this->assertSame([$close->id], $rows->pluck('notifiable_id')->map(fn ($v) => (int) $v)->all());
        $this->assertStringContainsString('18,000', $rows[0]->data);

        // not again this month; once more next month while still close
        $this->artisan('notify:tbp-near')->assertSuccessful();
        $this->assertSame(1, $this->pushes('You are close to'));
        Carbon::setTestNow('2027-01-05 10:00:00');
        $this->artisan('notify:tbp-near')->assertSuccessful();
        $this->assertSame(2, $this->pushes('You are close to'));
        Carbon::setTestNow();
    }
}
