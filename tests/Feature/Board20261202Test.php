<?php

namespace Tests\Feature;

use App\Models\AdvanceBooking;
use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\Rank;
use App\Models\SalesReturn;
use App\Models\Stock;
use App\Models\SupportTicket;
use App\Models\TbpAward;
use App\Models\User;
use App\Services\AdvanceBookingService;
use App\Services\SalesReturnService;
use App\Services\TbpAwardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Board 2026-12-02: "Give Award" on Ranked Distributor, the sales return confirmed by the
 * distributor's code and passed on to their cash wallet, advance bookings held by Head Office,
 * and the Settlements line of the admin To-do.
 */
class Board20261202Test extends TestCase
{
    use RefreshDatabase;

    protected Branch $branch;

    protected CatalogProduct $coin;

    protected CatalogProduct $cash;

    protected Member $member;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Branch::create(['id' => 1, 'name' => 'HQ', 'country' => 'IN', 'level' => 'hq', 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Taluka Branch', 'country' => 'IN', 'level' => 'taluka', 'is_active' => true]);
        $this->coin = CatalogProduct::create([
            'code' => '13', 'name' => ['en' => '4 g Gold'], 'material' => 'gold', 'default_weight' => 4, 'gm_margin' => 0,
            'making_charge_pct' => 0, 'wastage_charge_pct' => 0, 'hallmark_charge' => 0, 'gst_pct' => 0, 'is_active' => true,
        ]);
        $this->cash = CatalogProduct::create(['code' => '3', 'name' => ['en' => 'CASH'], 'material' => 'cash', 'default_weight' => 0,
            'gm_margin' => 0, 'gst_pct' => 0, 'is_active' => true]);
        LiveRate::create(['country' => 'IN', 'gold' => 10000, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);

        foreach ([['MEMBER', 0, 0], ['TALUK_DIRECTOR', 1, 1800], ['DISTRICT_DIRECTOR', 2, 50000], ['ZONAL_DIRECTOR', 3, 600000]] as [$code, $depth, $amount]) {
            Rank::create(['code' => $code, 'name' => ['en' => $code], 'depth' => $depth, 'reward_amount' => $amount, 'is_active' => true]);
        }
        $this->member = Member::forceCreate(['member_code' => 'LJT01', 'name' => 'Buyer', 'phone' => '9000000001', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::where('code', 'DISTRICT_DIRECTOR')->value('id')]);

        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'hq@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->actingAs($this->admin);
    }

    public function test_give_award_credits_the_wallet_unless_already_given(): void
    {
        $taluk = Rank::where('code', 'TALUK_DIRECTOR')->value('id');
        $district = Rank::where('code', 'DISTRICT_DIRECTOR')->value('id');

        // a District distributor has two stages to settle; Zonal is not reached
        $this->assertSame([$taluk, $district], TbpAwardService::pending($this->member)->map(fn ($s) => $s['rank']->id)->all());

        $res = app(TbpAwardService::class)->give($this->member, [
            $taluk => ['amount' => 1800, 'already_given' => true],
            $district => ['amount' => 45000, 'already_given' => false],
        ], 'board', $this->admin->id);

        $this->assertEquals(45000.0, $res['credited']);
        $this->assertSame(2, $res['recorded']);
        $wallet = MemberWallet::find($this->member->id);
        $this->assertEquals(45000.0, (float) $wallet->cash_balance);
        $this->assertEquals(45000.0, (float) $wallet->earning_total);
        $this->assertTrue(TbpAward::where('rank_id', $taluk)->value('already_given') == 1);
        $this->assertTrue(TbpAwardService::pending($this->member->fresh())->isEmpty());

        // a second click cannot pay it twice
        app(TbpAwardService::class)->give($this->member->fresh(), [$district => ['amount' => 45000]], null, $this->admin->id);
        $this->assertEquals(45000.0, (float) $wallet->fresh()->cash_balance);
    }

    public function test_an_award_not_ticked_needs_an_amount(): void
    {
        $this->expectException(HttpException::class);
        app(TbpAwardService::class)->give($this->member, [Rank::where('code', 'DISTRICT_DIRECTOR')->value('id') => ['amount' => 0]], null, null);
    }

    /** The bill the distributor bought on: 2 coins of 4 g. */
    protected function bill(): void
    {
        $invoiceId = DB::table('sales_invoices')->insertGetId([
            'invoice_no' => 'INV-RB-0001', 'date' => '2026-11-01', 'customer_member_id' => $this->member->id, 'customer_name' => 'Buyer',
            'branch_id' => $this->branch->id, 'grand_total' => 80000, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sale_lines')->insert(['invoice_id' => $invoiceId, 'catalog_product_id' => $this->coin->id, 'material' => 'gold',
            'description' => 'gold', 'qty' => 8, 'rate' => 10000, 'line_total' => 80000]);
    }

    /** What the Sales Returns form sends, with the code the distributor read out. */
    protected function returnData(?string $code): array
    {
        return ['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'bill_no' => 'INV-RB-0001', 'require_bill' => true,
            'require_otp' => true, 'otp_code' => $code, 'catalog_product_id' => $this->coin->id, 'quantity' => 1];
    }

    /** Stand in for the code that went to the distributor's inbox. */
    protected function plantCode(string $code, float $qty = 1): void
    {
        \Illuminate\Support\Facades\Cache::put('sales-return-code:' . $this->branch->id . ':' . $this->member->id, [
            'hash' => \Illuminate\Support\Facades\Hash::make($code), 'for' => 'INV-RB-0001|' . $this->coin->id . '|' . $qty, 'attempts' => 0,
        ], now()->addMinutes(10));
    }

    protected function billedReturn(): SalesReturn
    {
        $this->bill();
        $this->plantCode('123456');

        return app(SalesReturnService::class)->create($this->returnData('123456'));
    }

    public function test_sales_return_is_saved_only_with_the_distributors_code(): void
    {
        $svc = app(SalesReturnService::class);
        $this->bill();
        $refused = function (?string $code, string $why) use ($svc) {
            try {
                $svc->create($this->returnData($code));
                $this->fail('saved: ' . $why);
            } catch (HttpException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        };

        $refused('123456', 'send the code first');           // nothing was sent yet
        $svc->sendCode($this->branch->id, $this->member->id, 'INV-RB-0001', $this->coin->id, 1);
        $this->assertSame(1, $this->member->notifications()->count());   // the code is in the app inbox
        $refused(null, 'Enter the code');
        $this->plantCode('123456');
        $refused('000000', 'Wrong code');
        $this->plantCode('123456', 2);                        // a code sent for 2 pieces does not pass 1
        $refused('123456', 'changed after the code was sent');
        $this->assertSame(0, SalesReturn::count());           // nothing waits in the table for a code

        $this->plantCode('123456');
        $return = $svc->create($this->returnData('123456'));
        $this->assertSame(SalesReturn::STATUS_PENDING, $return->status);
        $this->assertNotNull($return->otp_verified_at);
        $refused('123456', 'send the code first');           // one code, one return
    }

    public function test_sales_return_is_paid_on_to_the_distributors_wallet(): void
    {
        $svc = app(SalesReturnService::class);
        $return = $this->billedReturn();

        // 4 g × 10,000 = 40,000 + PCR amount 4 g × 50 = 200
        $svc->markCollected($return);
        $return->refresh();
        $this->assertEquals(40200.0, (float) $this->branch->fresh()->digi_cash_balance);
        $this->assertTrue(SalesReturnService::awaitsDisbursal($return));

        $this->assertEquals(40200.0, $svc->disburse($return, $this->admin->id));
        $this->assertEquals(0.0, (float) $this->branch->fresh()->digi_cash_balance);
        $this->assertEquals(40200.0, (float) MemberWallet::find($this->member->id)->cash_balance);
        $this->assertFalse(SalesReturnService::awaitsDisbursal($return->fresh()));

        $this->expectException(HttpException::class);   // never twice
        $svc->disburse($return->fresh());
    }

    public function test_the_branch_cannot_pay_a_return_from_an_empty_digi_cash(): void
    {
        $svc = app(SalesReturnService::class);
        $return = $this->billedReturn();
        $svc->markCollected($return);
        $this->branch->update(['digi_cash_balance' => 100]);

        $this->expectException(HttpException::class);
        $svc->disburse($return->fresh());
    }

    public function test_cash_booking_is_approved_only_when_fully_collected(): void
    {
        $svc = app(AdvanceBookingService::class);
        $booking = $svc->create(['branch_id' => $this->branch->id, 'kind' => 'cash', 'purpose' => 'Taluka Dealership for a customer',
            'target_amount' => 500000, 'amount' => 100000, 'urn_no' => 'utr 001']);
        $this->assertSame('ADV-000001', $booking->booking_no);
        $this->assertEquals(400000.0, $booking->balance());

        try {
            $svc->approve($booking, $this->admin);
            $this->fail('approved before the target was collected');
        } catch (HttpException $e) {
            $this->assertStringContainsString('still to be collected', $e->getMessage());
        }
        try {   // a bank reference is used once
            $svc->topUp($booking, 1000, 'UTR 001');
            $this->fail('UTR reused');
        } catch (HttpException) {
        }
        try {   // never more than the target
            $svc->topUp($booking, 400001, 'UTR 002');
            $this->fail('over-collected');
        } catch (HttpException) {
        }

        $svc->topUp($booking, 400000, 'UTR 002');
        $approved = $svc->approve($booking->fresh(), $this->admin);

        $this->assertSame(AdvanceBooking::STATUS_APPROVED, $approved->status);
        $this->assertNotNull($approved->order_request_id);
        $this->assertEquals(500000.0, (float) Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $this->cash->id)->value('quantity'));
        $this->assertEquals(0.0, (float) $this->branch->fresh()->digi_cash_balance);
    }

    public function test_gold_booking_gives_whole_pieces_at_the_approval_day_rate(): void
    {
        $svc = app(AdvanceBookingService::class);
        // user 2026-12-06: gold and silver are no longer booked …
        foreach (['gold', 'silver'] as $kind) {
            try {
                $svc->create(['branch_id' => $this->branch->id, 'kind' => $kind, 'catalog_product_id' => $this->coin->id,
                    'purpose' => 'Wedding order', 'target_amount' => 100000, 'amount' => 100000, 'urn_no' => 'UTR 01' . $kind]);
                $this->fail($kind . ' was booked');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertStringContainsString('cash stock only', $e->getMessage());
            }
        }
        // … a gold booking made before that is still approved as it was
        $booking = $svc->create(['branch_id' => $this->branch->id, 'kind' => 'cash',
            'purpose' => 'Wedding order', 'target_amount' => 100000, 'amount' => 100000, 'urn_no' => 'UTR 010']);
        $booking->update(['kind' => 'gold', 'catalog_product_id' => $this->coin->id]);

        // booked at 10,000 a gram; the rate of the approval day is 11,000 → a coin costs 44,000
        LiveRate::create(['country' => 'IN', 'gold' => 11000, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()->addMinute()]);
        $approved = $svc->approve($booking, $this->admin);

        $this->assertEquals(2.0, (float) $approved->pieces);
        $this->assertEquals(11000.0, (float) $approved->rate);
        $this->assertEquals(2.0, (float) Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $this->coin->id)->value('quantity'));
        $this->assertEquals(12000.0, (float) $approved->refunded_amount);
        $this->assertEquals(12000.0, (float) $this->branch->fresh()->digi_cash_balance);
    }

    /** Board 2026-12-08: booked against a scheme — minimum × 1 … 10, advance at least 10 %, receipt kept. */
    public function test_a_booking_follows_its_scheme(): void
    {
        $svc = app(AdvanceBookingService::class);
        $plan = \App\Models\Plan::create(['code' => 'P203', 'name' => ['en' => 'Taluka Dealership'], 'type' => 'digital',
            'min_value' => 500000, 'is_active' => true]);
        $capped = \App\Models\Plan::create(['code' => 'P210', 'name' => ['en' => 'Area Distributor'], 'type' => 'digital',
            'min_value' => 15000, 'max_value' => 100000, 'is_active' => true]);

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], array_keys(AdvanceBooking::valuesFor($plan)));
        $this->assertEquals(5000000.0, AdvanceBooking::valuesFor($plan)[10]);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_keys(AdvanceBooking::valuesFor($capped)));   // never above the scheme's own ceiling

        // board 2026-12-09: any value from the minimum up to the scheme's ceiling — no longer a multiple only
        $base = ['branch_id' => $this->branch->id, 'kind' => 'cash', 'purpose' => 'Dealership', 'plan_id' => $plan->id];
        foreach ([[499999, 75000, 'minimum', $plan], [100001, 20000, 'maximum', $capped], [1000000, 99999, 'at least 10 %', $plan]] as $i => [$target, $paid, $why, $scheme]) {
            try {
                $svc->create(['plan_id' => $scheme->id, 'target_amount' => $target, 'amount' => $paid, 'urn_no' => 'UTR 05' . $i] + $base);
                $this->fail("booked ₹{$target} with ₹{$paid}");
            } catch (HttpException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }

        $booking = $svc->create($base + ['target_amount' => 750000, 'amount' => 75000, 'urn_no' => 'UTR 059',
            'attachment' => 'advance-booking-receipts/slip.pdf']);
        $this->assertSame($plan->id, (int) $booking->plan_id);
        $this->assertEquals(675000.0, $booking->balance());
        $this->assertSame('advance-booking-receipts/slip.pdf', $booking->payments()->sole()->attachment);

        // the form: scheme, value and receipt are asked for
        \Livewire\Livewire::test(\App\Filament\Resources\AdvanceBookingResource\Pages\ManageAdvanceBookings::class)
            ->callAction('book', data: ['branch_id' => $this->branch->id, 'amount' => 1, 'urn_no' => 'UTR 060'])
            ->assertHasActionErrors(['plan_id' => 'required', 'target_amount' => 'required', 'attachment' => 'required']);
        $this->assertSame(1, AdvanceBooking::count());
    }

    public function test_rejected_booking_returns_the_fund_to_the_branch_digi_cash(): void
    {
        $svc = app(AdvanceBookingService::class);
        $booking = $svc->create(['branch_id' => $this->branch->id, 'kind' => 'cash', 'purpose' => 'Dealership',
            'target_amount' => 500000, 'amount' => 150000, 'urn_no' => 'UTR 020']);

        $rejected = $svc->reject($booking, 'Customer withdrew', $this->admin);

        $this->assertSame(AdvanceBooking::STATUS_REJECTED, $rejected->status);
        $this->assertEquals(150000.0, (float) $this->branch->fresh()->digi_cash_balance);
        $this->assertNull(Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $this->cash->id)->value('quantity'));
    }

    public function test_the_pages_carry_the_new_buttons(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->actingAs(User::where('email', 'admin@lordicl.com')->firstOrFail());
        $district = Rank::where('code', 'DISTRICT_DIRECTOR')->value('id');
        $this->member->update(['rank_id' => $district]);

        \Livewire\Livewire::test(\App\Filament\Pages\RankedDistributors::class)
            ->assertTableActionVisible('give_award', $this->member)
            ->callTableAction('give_award', $this->member, data: ['awards' => [$district => ['amount' => 50000, 'already_given' => false]]])
            ->assertHasNoTableActionErrors();
        $this->assertEquals(50000.0, (float) MemberWallet::find($this->member->id)->cash_balance);
        $this->assertSame(0, TbpAwardService::pending($this->member->fresh())->count());

        // the create form itself asks for the distributor's code and refuses a wrong one
        $this->bill();
        $this->plantCode('123456');
        // board 2026-12-06: the bill's items are listed, the pieces of each are typed
        $form = ['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'bill_no' => 'INV-RB-0001',
            'bill_lines' => [['catalog_product_id' => $this->coin->id, 'left' => '8', 'quantity' => 1]]];
        \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\CreateSalesReturn::class)
            ->fillForm($form)->call('create')->assertHasFormErrors(['otp_code' => 'required']);
        \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\CreateSalesReturn::class)
            ->fillForm($form + ['otp_code' => '000000'])->call('create');
        $this->assertSame(0, SalesReturn::count());
        // more pieces than the bill has left (8) are refused on the form itself (user 2026-12-06)
        \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\CreateSalesReturn::class)
            ->fillForm(['bill_lines' => [['catalog_product_id' => $this->coin->id, 'left' => '99', 'quantity' => 9]], 'otp_code' => '123456'] + $form)
            ->call('create')->assertHasFormErrors();
        $this->assertSame(0, SalesReturn::count());
        \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\CreateSalesReturn::class)
            ->fillForm($form + ['otp_code' => '123456'])->call('create')->assertHasNoFormErrors();
        $return = SalesReturn::sole();
        \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\ListSalesReturns::class)
            ->assertTableActionVisible('collect', $return)
            ->assertTableActionVisible('pay_distributor', $return);   // user 2026-12-17: paid first, coins later

        $booking = app(AdvanceBookingService::class)->create(['branch_id' => $this->branch->id, 'kind' => 'cash', 'purpose' => 'Dealership',
            'target_amount' => 500000, 'amount' => 150000, 'urn_no' => 'UTR 040']);
        \Livewire\Livewire::test(\App\Filament\Resources\AdvanceBookingResource\Pages\ManageAdvanceBookings::class)
            ->assertTableActionDisabled('approve', $booking)
            ->assertTableActionEnabled('reject', $booking)
            ->assertTableActionVisible('top_up', $booking);

        \Livewire\Livewire::test(\App\Filament\Resources\MemberContractResource\Pages\ListMemberContracts::class)->assertOk();
    }

    public function test_promotions_feed_lists_who_was_promoted_without_business_value(): void
    {
        $taluk = Rank::where('code', 'TALUK_DIRECTOR')->value('id');
        $district = Rank::where('code', 'DISTRICT_DIRECTOR')->value('id');
        \App\Models\RankChange::create(['member_id' => $this->member->id, 'from_rank_id' => $taluk, 'to_rank_id' => $district,
            'direction' => 'up', 'changed_at' => now()->subDays(3), 'source' => 'billing']);
        \App\Models\RankChange::create(['member_id' => $this->member->id, 'from_rank_id' => Rank::where('code', 'MEMBER')->value('id'),
            'to_rank_id' => $taluk, 'direction' => 'up', 'changed_at' => now()->subDays(90), 'source' => 'billing']);
        \Laravel\Sanctum\Sanctum::actingAs($this->member, ['*']);

        $recent = $this->getJson('/api/v1/community/promotions?period=recent', ['X-App-Version' => '3.11.18'])->assertOk()->json('data');
        $this->assertCount(1, $recent);   // one card a distributor: the latest promotion
        $this->assertSame('LJT01', $recent[0]['member_code']);
        $this->assertSame('TALUK_DIRECTOR', $recent[0]['from_rank']);
        $this->assertSame('DISTRICT_DIRECTOR', $recent[0]['to_rank']);
        $this->assertArrayNotHasKey('bv', $recent[0]);

        // "all" = holders of a stage, by the date the stage still held was reached
        $all = $this->getJson('/api/v1/community/promotions?period=all')->assertOk()->json('data');
        $this->assertSame(now()->subDays(3)->toDateString(), $all[0]['achieved_on']);

        // Board 2026-12-04: the home lists run by hierarchy — the highest stage first, the newest
        // first within a stage — and show 50.
        $zonal = Rank::where('code', 'ZONAL_DIRECTOR')->value('id');
        $make = fn (string $code, int $toRank, int $daysAgo) => \App\Models\RankChange::create([
            'member_id' => Member::forceCreate(['member_code' => $code, 'name' => $code, 'phone' => '9' . str_pad((string) crc32($code), 9, '0', STR_PAD_LEFT),
                'branch_id' => $this->branch->id, 'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $toRank])->id,
            'from_rank_id' => $taluk, 'to_rank_id' => $toRank, 'direction' => 'up', 'changed_at' => now()->subDays($daysAgo), 'source' => 'billing']);
        $make('TALUK-NEW', $taluk, 1);      // the newest promotion, but the lowest stage
        $make('ZONAL-OLD', $zonal, 20);     // the oldest, but the highest stage
        $make('DIST-NEW', $district, 2);

        $recent = collect($this->getJson('/api/v1/community/promotions?period=recent', ['X-App-Version' => '3.11.18'])->assertOk()->json('data'));
        $this->assertSame(['ZONAL-OLD', 'DIST-NEW', 'LJT01', 'TALUK-NEW'], $recent->pluck('member_code')->all());

        foreach (range(1, 60) as $i) {
            $make('TK' . $i, $taluk, 5);
        }
        $recent = collect($this->getJson('/api/v1/community/promotions?period=recent', ['X-App-Version' => '3.11.18'])->assertOk()->json('data'));
        $this->assertCount(50, $recent);
        $this->assertSame('ZONAL-OLD', $recent[0]['member_code']);   // the top of the hierarchy is never pushed out by numbers
    }

    public function test_attendance_is_open_ten_to_seven_and_closes_open_check_ins_as_improper(): void
    {
        $svc = app(\App\Services\Payroll\AttendanceService::class);
        $this->assertFalse($svc::isOpen(\Illuminate\Support\Carbon::parse('2026-12-02 09:59')));
        $this->assertTrue($svc::isOpen(\Illuminate\Support\Carbon::parse('2026-12-02 10:00')));
        $this->assertTrue($svc::isOpen(\Illuminate\Support\Carbon::parse('2026-12-02 18:59')));
        $this->assertFalse($svc::isOpen(\Illuminate\Support\Carbon::parse('2026-12-02 19:00')));

        $other = Member::forceCreate(['member_code' => 'LJT02', 'name' => 'Other', 'phone' => '9000000002', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $this->member->rank_id]);
        $profile = fn (Member $m) => \App\Models\EmployeeProfile::create(['member_id' => $m->id, 'employee_code' => 'EMP-' . $m->member_code,
            'date_of_joining' => now()->subYear(), 'status' => 'active'])->id;
        $open = \App\Models\AttendanceRecord::forceCreate(['employee_profile_id' => $profile($this->member), 'date' => today()->toDateString(),
            'check_in_at' => now(), 'status' => 'present', 'source' => 'app']);
        $done = \App\Models\AttendanceRecord::forceCreate(['employee_profile_id' => $profile($other), 'date' => today()->toDateString(),
            'check_in_at' => now(), 'check_out_at' => now(), 'status' => 'present', 'source' => 'app']);

        $this->artisan('attendance:auto-close')->assertSuccessful();

        $this->assertSame($svc::IMPROPER_NOTE, $open->fresh()->note);
        $this->assertNull($open->fresh()->check_out_at);   // no check-out time is invented
        $this->assertNull($done->fresh()->note);
    }

    public function test_todo_has_a_settlements_line_counted_once(): void
    {
        SupportTicket::create(['ticket_no' => 'TKT-1', 'subject' => 'Settle my contract', 'category' => 'settlement', 'status' => 'open']);
        SupportTicket::create(['ticket_no' => 'TKT-2', 'subject' => 'Other', 'category' => 'general', 'status' => 'open']);

        $items = collect(\App\Support\AdminTodo::items())->keyBy('label');
        $this->assertSame(1, $items['Settlements']['count']);
        $this->assertSame(1, $items['Distributor Tickets']['count']);
    }

    public function test_track_utr_shows_the_order_and_the_booking_payment(): void
    {
        app(AdvanceBookingService::class)->create(['branch_id' => $this->branch->id, 'kind' => 'cash', 'purpose' => 'Dealership',
            'target_amount' => 500000, 'amount' => 150000, 'urn_no' => 'UTR 030']);
        $order = app(\App\Services\BranchOrderService::class)->submit(['branch_id' => $this->branch->id, 'requested_by' => $this->admin->id,
            'lines' => [['catalog_product_id' => $this->coin->id, 'weight' => 4]], 'payment_type' => 'online', 'urn_no' => 'utr 031', 'urn_amount' => 40000]);

        \Livewire\Livewire::test(\App\Filament\Pages\Track\TrackUtr::class)
            ->set('data.query', 'utr 031')->call('lookup')
            ->assertSee($order->request_no)->assertSee('road map');
        \Livewire\Livewire::test(\App\Filament\Pages\Track\TrackUtr::class)
            ->set('data.query', 'UTR 030')->call('lookup')
            ->assertSee('ADV-000001');
    }

    /** User 2026-12-17: the distributor is settled at once, Head Office collects the coins later. */
    public function test_a_return_is_paid_before_its_coins_are_collected(): void
    {
        $svc = app(SalesReturnService::class);
        $return = $this->billedReturn();
        $digi = (float) $this->branch->fresh()->digi_cash_balance;
        $page = \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\ListSalesReturns::class)
            ->assertTableActionVisible('pay_distributor', $return)->assertTableActionVisible('collect', $return)
            ->filterTable('to_pay')->assertCanSeeTableRecords([$return])->removeTableFilter('to_pay')
            ->callTableAction('pay_distributor', $return)->assertHasNoTableActionErrors();
        $return->refresh();
        $this->assertSame(['pending', 40200.0, 40200.0], [$return->status, (float) $return->disbursed_amount, (float) MemberWallet::find($this->member->id)->cash_balance]);
        $page->assertSee('Paid — coins to be collected')->assertTableActionHidden('pay_distributor', $return)
            ->assertTableActionHidden('cancel', $return)->assertTableActionVisible('collect', $return)
            ->filterTable('paid_ahead')->assertCanSeeTableRecords([$return]);
        foreach ([fn () => $svc->disburse($return), fn () => $svc->cancel($return)] as $do) {
            try {
                $do();
                $this->fail('allowed twice');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }

        // the coins come in later: Head Office stock, and nobody is credited a second time
        $page->callTableAction('collect', $return)->assertHasNoTableActionErrors();
        $return->refresh();
        $this->assertSame(['collected', 0.0, 0.0], [$return->status, (float) $return->settled_amount, SalesReturnService::payable($return)]);
        $this->assertSame($digi, (float) $this->branch->fresh()->digi_cash_balance);
        $this->assertEquals(40200.0, (float) MemberWallet::find($this->member->id)->cash_balance);
        $this->assertEquals(1.0, (float) Stock::where('branch_id', 1)->where('catalog_product_id', $this->coin->id)->value('quantity'));
    }

    public function test_a_dealer_cannot_pay_a_return_before_the_coins_are_collected(): void
    {
        $return = $this->billedReturn();
        \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'distributor']);
        $dealer = User::forceCreate(['name' => 'D', 'email' => 'd@example.test', 'password' => bcrypt('x'), 'status' => 'active', 'branch_id' => $this->branch->id]);
        $dealer->assignRole('distributor');
        $this->actingAs($dealer);
        $this->expectExceptionMessage('Head Office pays');
        app(SalesReturnService::class)->disburse($return);
    }
}
