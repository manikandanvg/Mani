<?php

namespace Tests\Feature\Api;

use App\Models\Branch;
use App\Models\Member;
use App\Models\Rank;
use App\Models\RankChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Management 2026-12-04 — the app's home rows: "Dealers Based on Monthly Score" (top 20
 * dealerships of the month, Head Office left out) and "Company Promoted" by category.
 */
class HomeRowsTest extends TestCase
{
    use RefreshDatabase;

    protected array $ranks = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['MEMBER', 'TALUK_DIRECTOR', 'DISTRICT_DIRECTOR', 'ZONAL_DIRECTOR', 'STATE_DIRECTOR', 'CORPORATE_DIRECTOR'] as $depth => $code) {
            $this->ranks[$code] = Rank::create(['code' => $code, 'name' => ['en' => ucwords(strtolower(str_replace('_DIRECTOR', ' Admin', $code)))],
                'depth' => $depth, 'is_active' => true])->id;
        }
    }

    protected function member(string $code, string $rank, ?int $reachedDaysAgo = null, string $status = 'active'): Member
    {
        $m = Member::forceCreate(['member_code' => $code, 'name' => 'Name ' . $code, 'phone' => '9' . str_pad((string) (Member::max('id') + 1), 9, '0', STR_PAD_LEFT),
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => $status, 'rank_id' => $this->ranks[$rank], 'city' => 'Salem']);
        if ($reachedDaysAgo !== null) {
            RankChange::create(['member_id' => $m->id, 'from_rank_id' => $this->ranks['MEMBER'], 'to_rank_id' => $this->ranks[$rank],
                'direction' => 'up', 'changed_at' => now()->subDays($reachedDaysAgo), 'source' => 'billing']);
        }

        return $m;
    }

    public function test_company_promoted_runs_by_category_earlier_holders_first(): void
    {
        $this->member('DIST-NEW', 'DISTRICT_DIRECTOR', 2);
        $this->member('DIST-OLD', 'DISTRICT_DIRECTOR', 200);
        $this->member('DIST-LEGACY', 'DISTRICT_DIRECTOR');          // held since before the register: no date
        $this->member('ZONAL-NEW', 'ZONAL_DIRECTOR', 1);
        $this->member('ZONAL-OLD', 'ZONAL_DIRECTOR', 400);
        $this->member('STATE-1', 'STATE_DIRECTOR', 30);
        $this->member('CORP-1', 'CORPORATE_DIRECTOR', 5);
        $this->member('TALUK-1', 'TALUK_DIRECTOR', 3);              // not one of the four categories
        $this->member('ZONAL-GONE', 'ZONAL_DIRECTOR', 900, 'inactive');
        Sanctum::actingAs($this->member('VIEWER', 'MEMBER'), ['*']);

        // the build in distributors' hands (3.11.17) asks for its first home row as `recent`
        $rows = collect($this->getJson('/api/v1/community/promotions?period=recent', ['X-App-Version' => '3.11.17'])->assertOk()->json('data'));
        $this->assertSame(['CORP-1', 'STATE-1', 'ZONAL-OLD', 'ZONAL-NEW', 'DIST-LEGACY', 'DIST-OLD', 'DIST-NEW'], $rows->pluck('member_code')->all());
        $this->assertSame(['Corporate', 'State', 'Zonal', 'Zonal', 'District', 'District', 'District'], $rows->pluck('category')->all());
        $this->assertSame(now()->subDays(400)->toDateString(), $rows[2]['achieved_on']);
        $this->assertNull($rows[4]['achieved_on']);
        $this->assertArrayNotHasKey('bv', $rows[0]);

        // a later build asks for it by name, and its `recent` is the last 30 days again
        $this->assertSame($rows->pluck('member_code')->all(),
            collect($this->getJson('/api/v1/community/promotions?period=holders', ['X-App-Version' => '3.11.18'])->json('data'))->pluck('member_code')->all());
        $recent = collect($this->getJson('/api/v1/community/promotions?period=recent', ['X-App-Version' => '3.11.18'])->json('data'));
        $this->assertContains('TALUK-1', $recent->pluck('member_code')->all());
        $this->assertNotContains('ZONAL-OLD', $recent->pluck('member_code')->all());

        // a category never carries more than fifty
        foreach (range(1, 55) as $i) {
            $this->member('DX' . $i, 'DISTRICT_DIRECTOR', 10);
        }
        $rows = collect($this->getJson('/api/v1/community/promotions?period=holders')->json('data'));
        $this->assertSame(50, $rows->where('category', 'District')->count());
        $this->assertSame('CORP-1', $rows[0]['member_code']);
    }

    public function test_top_dealers_of_the_month_leave_head_office_out_and_send_no_amount(): void
    {
        $branch = fn (string $name, string $level, array $extra = []) => Branch::create(array_merge(['name' => $name, 'level' => $level, 'is_active' => true,
            'city' => 'Erode', 'address' => '12 Main Road', 'pincode' => '638001', 'phone' => '9000011111', 'incharge' => 'Incharge of ' . $name], $extra));
        $hq = $branch('Head Office', 'hq');
        $a = $branch('Alpha Jewels', 'taluk');
        $b = $branch('Beta Jewels', 'district');
        $c = $branch('Gamma Jewels', 'taluk');               // no bill this month
        $closed = $branch('Closed Jewels', 'taluk', ['is_active' => false]);

        $bill = fn (Branch $br, float $amount, string $date, array $extra = []) => DB::table('sales_invoices')->insert([
            'invoice_no' => 'INV-' . uniqid(), 'date' => $date, 'customer_name' => 'X', 'branch_id' => $br->id, 'grand_total' => $amount,
            'status' => 'paid', 'created_at' => now(), 'updated_at' => now()] + $extra);
        $today = now()->toDateString();
        $bill($hq, 900000, $today);
        // dealers only: an Area Distributor, a Sub Dealer and a Retailer never show, whatever they billed
        foreach (['area_dealer', 'sub_dealer', 'reseller'] as $level) {
            $bill($branch('Big ' . $level, $level), 800000, $today);
        }
        $bill($branch('Wholesale House', 'wholesaler'), 100, $today);
        $bill($a, 5000, $today);
        $bill($b, 20000, $today);
        $bill($b, 1000, $today);
        $bill($closed, 70000, $today);
        $bill($c, 99000, now()->subMonthNoOverflow()->toDateString());   // last month does not count
        $bill($a, 500000, $today, ['cancelled_at' => now()]);            // nor does a cancelled bill

        // Beta's own login is the person in charge: MAP ID, phone and photo come from it
        $login = \App\Models\User::forceCreate(['name' => 'Beta Owner', 'email' => 'beta@example.test', 'password' => bcrypt('x'), 'branch_id' => $b->id,
            'status' => 'active', 'member_code' => 'LJB777', 'phone' => '9888877777']);
        $role = \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'distributor', 'guard_name' => 'web']);
        $login->assignRole($role);
        $owner = $this->member('LJB777', 'TALUK_DIRECTOR');
        $owner->forceFill(['photo_path' => 'members/beta.jpg'])->save();

        Sanctum::actingAs($this->member('VIEWER', 'MEMBER'), ['*']);
        $res = $this->getJson('/api/v1/community/top-dealers')->assertOk();
        $rows = collect($res->json('data'));

        $this->assertSame(['Beta Jewels', 'Alpha Jewels', 'Wholesale House'], $rows->pluck('name')->all());
        $this->assertSame(now()->format('Y-m'), $res->json('month'));
        $this->assertSame([1, 2, 3], $rows->pluck('position')->all());
        $this->assertSame('LJB777', $rows[0]['map_id']);
        $this->assertSame('9888877777', $rows[0]['phone']);
        $this->assertStringContainsString('members/beta.jpg', (string) $rows[0]['photo_url']);
        $this->assertSame('12 Main Road', $rows[0]['address']);
        $this->assertSame('Erode', $rows[0]['city']);
        $this->assertSame('9000011111', $rows[1]['phone']);   // no login: the branch's own phone
        $this->assertNull($rows[1]['map_id']);
        $this->assertArrayNotHasKey('sales_value', $rows[0]);
    }
}
