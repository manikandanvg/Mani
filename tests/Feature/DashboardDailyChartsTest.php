<?php

namespace Tests\Feature;

use App\Filament\Widgets\CommissionFlowChart;
use App\Filament\Widgets\DailyJoiningsChart;
use App\Filament\Widgets\DailyPayoutChart;
use App\Filament\Widgets\DailyStockActivityChart;
use App\Filament\Widgets\DailyTicketsChart;
use App\Filament\Widgets\SalesRenewalChart;
use App\Models\Branch;
use App\Models\Member;
use App\Models\Rank;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** User 2026-12-22: the dashboard charts show the daily activity as bars. */
class DashboardDailyChartsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'distributor', 'support'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }
        Branch::create(['id' => 1, 'name' => 'HQ', 'country' => 'IN', 'level' => 'hq', 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Salem Branch', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Member'], 'depth' => 0, 'is_active' => true]);
    }

    private function user(string $role, ?Branch $branch = null): User
    {
        $u = User::forceCreate(['name' => ucfirst($role), 'email' => $role . '@example.test', 'password' => bcrypt('x'), 'status' => 'active', 'branch_id' => $branch?->id]);
        $u->assignRole($role);

        return $u;
    }

    private function joined(string $code, string $on, Branch $branch): void
    {
        Member::forceCreate(['member_code' => $code, 'name' => $code, 'phone' => '9' . str_pad((string) (Member::max('id') + 1), 9, '0', STR_PAD_LEFT),
            'branch_id' => $branch->id, 'joined_on' => $on, 'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::value('id')]);
    }

    /** The chart as the browser gets it: [type, labels, datasets]. */
    private function chart(string $widget, ?string $filter = null): array
    {
        $page = Livewire::test($widget);
        if ($filter !== null) {
            $page->set('filter', $filter);
        }
        $page->assertOk();
        $w = $page->instance();
        $data = (fn () => $this->getData())->call($w);

        return [(fn () => $this->getType())->call($w), $data['labels'], $data['datasets']];
    }

    public function test_head_office_charts_are_bars_one_per_day(): void
    {
        $this->joined('A1', now()->toDateString(), $this->branch);
        $this->joined('A2', now()->toDateString(), Branch::find(1));
        $this->joined('A3', now()->subDays(3)->toDateString(), $this->branch);
        $this->joined('OLD', now()->subDays(40)->toDateString(), $this->branch);
        $this->actingAs($this->user('super_admin'));

        foreach ([SalesRenewalChart::class, CommissionFlowChart::class, DailyJoiningsChart::class, DailyStockActivityChart::class] as $widget) {
            [$type, $labels] = $this->chart($widget);
            $this->assertSame(['bar', 14, now()->format('d M')], [$type, count($labels), end($labels)], $widget);
        }

        [, $labels, $sets] = $this->chart(DailyJoiningsChart::class);
        $this->assertSame('New distributors', $sets[0]['label']);
        $this->assertSame([1.0, 2.0], [$sets[0]['data'][10], $sets[0]['data'][13]]);   // 3 days ago, today
        $this->assertSame(3.0, array_sum($sets[0]['data']));                           // the one of 40 days ago is outside

        [, $labels, $sets] = $this->chart(DailyJoiningsChart::class, '30d');
        $this->assertSame([30, 3.0], [count($labels), array_sum($sets[0]['data'])]);
        [, $labels, $sets] = $this->chart(DailyJoiningsChart::class, '3');
        $this->assertSame([3, now()->format('M Y'), 4.0], [count($labels), end($labels), array_sum($sets[0]['data'])]);

        // booked and disbursed are two piles a day
        [, , $sets] = $this->chart(CommissionFlowChart::class);
        $this->assertSame(['booked' => 4, 'disbursed' => 4], array_count_values(array_column($sets, 'stack')));
        $this->assertStringContainsString('stacked: true', Livewire::test(CommissionFlowChart::class)->html());

        $this->assertFalse(DailyPayoutChart::canView());
        $this->assertFalse(DailyTicketsChart::canView());
    }

    public function test_a_dealer_sees_its_own_branch_and_its_payouts_by_the_day(): void
    {
        $this->joined('A1', now()->toDateString(), $this->branch);
        $this->joined('A2', now()->toDateString(), Branch::find(1));
        $member = Member::first();
        $box = \App\Models\Device::create(['name' => 'Box', 'serial_no' => 'B-1', 'board_type' => 'qr', 'branch_id' => $this->branch->id, 'status' => 'active'])->id;
        $row = ['member_id' => $member->id, 'branch_id' => $this->branch->id, 'wallet' => 'cash', 'created_at' => now(), 'updated_at' => now()];
        DB::table('wallet_withdrawals')->insert([
            $row + ['device_id' => $box, 'amount' => 500, 'status' => 'pending', 'disbursed_at' => null],
            $row + ['device_id' => $box, 'amount' => 300, 'status' => 'disbursed', 'disbursed_at' => now()],
            $row + ['device_id' => $box, 'amount' => 900, 'status' => 'cancelled', 'disbursed_at' => null],
        ]);
        $this->actingAs($this->user('distributor', $this->branch));

        [, , $sets] = $this->chart(DailyJoiningsChart::class);
        $this->assertSame(1.0, array_sum($sets[0]['data']));
        [$type, $labels, $sets] = $this->chart(DailyPayoutChart::class);
        $this->assertSame(['bar', 14, 800.0, 300.0], [$type, count($labels), end($sets[0]['data']), end($sets[1]['data'])]);
        $this->assertStringContainsString("toLocaleString('en-IN'", Livewire::test(DailyPayoutChart::class)->html());
        $this->assertFalse(CommissionFlowChart::canView());
    }

    public function test_support_sees_tickets_opened_and_closed_by_the_day(): void
    {
        $ticket = fn (int $n, string $status, $closed) => ['ticket_no' => 'TKT-' . $n, 'subject' => 'Help', 'status' => $status, 'closed_at' => $closed,
            'created_at' => now()->subDay(), 'updated_at' => now()];
        DB::table('support_tickets')->insert([$ticket(1, 'open', null), $ticket(2, 'closed', now())]);
        $this->actingAs($this->user('support'));

        $this->assertTrue(DailyTicketsChart::canView());
        [$type, , $sets] = $this->chart(DailyTicketsChart::class);
        $this->assertSame(['bar', 2.0, 1.0], [$type, $sets[0]['data'][12], $sets[1]['data'][13]]);
    }
}
