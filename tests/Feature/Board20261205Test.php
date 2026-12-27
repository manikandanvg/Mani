<?php

namespace Tests\Feature;

use App\Models\Bond;
use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Rank;
use App\Models\RedeemableQr;
use App\Models\RedemptionInvoice;
use App\Models\ResellerCommission;
use App\Models\SalesReturn;
use App\Models\Stock;
use App\Models\User;
use App\Services\BranchOrderService;
use App\Services\DealershipService;
use App\Services\Redeem\RedemptionCancelService;
use App\Services\Redeem\RedemptionService;
use App\Services\SalesReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Board 2026-12-05 (file 05-12-2026.md): dealer top-up from 20 % of the scheme minimum, restock
 * shut until the branch has billed 30 % of its limit, a pending QR taken back for cash stock,
 * staff phone / MAP ID on the returns and payout tables, and the redemption amount over the QR
 * worth deducted from the branch cash stock.
 */
class Board20261205Test extends TestCase
{
    use RefreshDatabase;

    protected Branch $hq;

    protected Branch $branch;

    protected CatalogProduct $coin;

    protected CatalogProduct $cash;

    protected Member $member;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'distributor']);
        $this->hq = Branch::create(['id' => 1, 'name' => 'HQ', 'country' => 'IN', 'level' => 'hq', 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Taluka Branch', 'city' => 'Salem', 'incharge' => 'Ravi', 'phone' => '0427000000',
            'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        // 1 g coin: 10,000 metal + 10 % making + 5 % wastage = 11,500, + 3 % GST 345 = 11,845
        $this->coin = CatalogProduct::create(['code' => 'G1', 'name' => ['en' => '1 g Gold'], 'material' => 'gold', 'default_weight' => 1,
            'gm_margin' => 50, 'making_charge_pct' => 10, 'wastage_charge_pct' => 5, 'hallmark_charge' => 0, 'gst_pct' => 3, 'is_active' => true]);
        $this->cash = CatalogProduct::create(['code' => '3', 'name' => ['en' => 'CASH'], 'material' => 'cash', 'default_weight' => 0,
            'gm_margin' => 0, 'gst_pct' => 0, 'is_active' => true]);
        LiveRate::create(['country' => 'IN', 'gold' => 10000, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);
        $rank = Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Member'], 'depth' => 0, 'is_active' => true]);
        $this->member = Member::forceCreate(['member_code' => 'LJT01', 'name' => 'Buyer', 'phone' => '9000000001', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank->id]);
        $this->admin = User::forceCreate(['name' => 'Admin', 'email' => 'hq@example.test', 'password' => bcrypt('x'), 'status' => 'active']);
        $this->actingAs($this->admin);
        BranchOrderService::forgetRestockHolds();
    }

    protected function tearDown(): void
    {
        BranchOrderService::$restockRule = false;   // released 2026-12-27
        parent::tearDown();
    }

    protected function qr(string $code, float $worth, array $extra = []): RedeemableQr
    {
        $plan = Plan::firstOrCreate(['code' => '500'], ['name' => ['en' => 'Plan 500'], 'plan_type' => 1, 'type' => 'digital', 'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $bond = Bond::create(['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id, 'bond_date' => now(),
            'value' => $worth, 'invoice_no' => 'INV-' . $code, 'status' => 'active']);

        return RedeemableQr::create(array_merge(['bond_id' => $bond->id, 'member_id' => $this->member->id, 'branch_id' => $this->branch->id,
            'invoice_no' => 'INV-' . $code, 'qr_code' => $code, 'qr_mode' => 'cash', 'kind' => 'billing', 'cash_worth' => $worth, 'status' => 'pending'], $extra));
    }

    protected function cashStock(?int $branchId = null): float
    {
        return (float) Stock::where('branch_id', $branchId ?? $this->branch->id)->where('catalog_product_id', $this->cash->id)->sum('quantity');
    }

    protected function redeem(RedeemableQr $qr, int $pieces, ?int $branchId = null): RedemptionInvoice
    {
        $svc = app(RedemptionService::class);
        $svc->generateOtp($qr);

        return $svc->redeem(['qr_code' => $qr->qr_code, 'branch_id' => $branchId ?? $this->branch->id, 'otp' => $qr->fresh()->otp,
            'lines' => [['catalog_product_id' => $this->coin->id, 'unit_weight' => 1, 'quantity' => $pieces]]]);
    }

    // ---- item 6 ----

    public function test_a_redemption_over_the_qr_worth_is_deducted_from_the_branch_cash_stock(): void
    {
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->cash->id, 'quantity' => 500]);

        // QR worth 20,000; two coins bill 23,690 → 3,690 over, taken from a cash stock of 500 → −3,190
        $invoice = $this->redeem($this->qr('QRX1', 20000), 2);
        $this->assertEquals(23690.0, (float) $invoice->grand_total);
        $this->assertEquals(3690.0, (float) $invoice->fresh()->excess_amount);
        $this->assertEquals(-3190.0, $this->cashStock());
        $this->assertSame(1, DB::table('stock_movements')->where('ref_type', RedemptionService::EXCESS_REF)->where('ref_id', $invoice->id)->count());

        // cancelling the redemption puts the deduction back
        app(RedemptionCancelService::class)->cancel($invoice, null, 'wrong items');
        $this->assertEquals(500.0, $this->cashStock());
    }

    public function test_head_office_and_an_exact_redemption_deduct_nothing(): void
    {
        Stock::create(['branch_id' => $this->hq->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);

        $atHq = $this->redeem($this->qr('QRX2', 20000), 2, $this->hq->id);
        $this->assertNull($atHq->fresh()->excess_amount);
        $this->assertEquals(0.0, $this->cashStock($this->hq->id));

        $exact = $this->redeem($this->qr('QRX3', 11845), 1);
        $this->assertNull($exact->fresh()->excess_amount);
        $this->assertEquals(0.0, $this->cashStock());
    }

    /** Board 2026-12-16 (reverses 2026-12-07): a settlement QR is redeemed on Redeem QR like any other — unless it waits on Sales Returns. */
    public function test_a_settlement_qr_is_redeemed_on_redeem_qr_unless_a_sales_return_awaits_approval(): void
    {
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);
        Stock::create(['branch_id' => $this->hq->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);

        // at its own branch and at Head Office alike
        foreach ([$this->branch->id, $this->hq->id] as $branchId) {
            $qr = $this->qr('QRSETB' . $branchId, 11845, ['kind' => 'settlement', 'only_branch_id' => $this->branch->id]);
            \Livewire\Livewire::test(\App\Filament\Pages\RedeemQr::class)
                ->set('data.qr_code', $qr->qr_code)->set('data.branch_id', $branchId)
                ->call('fetch')->assertSet('ctx.qr_id', $qr->id)->assertNoRedirect();
            $invoice = $this->redeem($qr, 1, $branchId);
            $this->assertSame('settlement', $invoice->qr->kind);
            $this->assertSame('redeemed', $qr->fresh()->status);
            $this->assertEquals(9.0, (float) Stock::where('branch_id', $branchId)->where('catalog_product_id', $this->coin->id)->value('quantity'));
        }

        // put on Sales Returns by the dealer: refused until Head Office decides, free again once rejected
        $settlement = $this->qr('QRSET1', 11845, ['kind' => 'settlement', 'only_branch_id' => $this->branch->id]);
        $return = SalesReturn::create(['return_no' => 'SR-T1', 'branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'material' => 'gold',
            'quantity' => 1, 'grams' => 1, 'rate' => 10000, 'credit_value' => 10000, 'status' => SalesReturn::STATUS_QR_APPROVAL, 'redeemable_qr_id' => $settlement->id]);
        \Livewire\Livewire::test(\App\Filament\Pages\RedeemQr::class)
            ->set('data.qr_code', 'QRSET1')->set('data.branch_id', $this->branch->id)
            ->call('fetch')->assertSet('ctx', null)->assertNotified('Cannot redeem this QR');
        $return->update(['status' => SalesReturn::STATUS_CANCELLED]);
        \Livewire\Livewire::test(\App\Filament\Pages\RedeemQr::class)
            ->set('data.qr_code', 'QRSET1')->set('data.branch_id', $this->branch->id)
            ->call('fetch')->assertSet('ctx.qr_id', $settlement->id);

        // Sales Returns opens with the branch, the distributor, the QR and its auto cart picked
        $form = \Livewire\Livewire::withQueryParams(['qr' => $settlement->id, 'branch' => $this->branch->id])
            ->test(\App\Filament\Resources\SalesReturnResource\Pages\CreateSalesReturn::class)
            ->assertFormSet(['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'bill_no' => 'QR:' . $settlement->id]);
        $this->assertEquals([$this->coin->id => 1], collect($form->get('data.qr_lines'))->pluck('quantity', 'catalog_product_id')->all());

        // an ordinary QR: fetched, redeemed for coins and restocked as always
        $bill = $this->qr('QRBIL1', 11845);
        \Livewire\Livewire::test(\App\Filament\Pages\RedeemQr::class)
            ->set('data.qr_code', 'QRBIL1')->set('data.branch_id', $this->branch->id)
            ->call('fetch')
            ->assertSet('ctx.qr_id', $bill->id)
            ->assertNoRedirect();
        $ordinary = $this->redeem($bill, 1);
        $this->assertSame('pending', app(BranchOrderService::class)->createFromRedemption($ordinary)->status);
    }

    // ---- item 2 ----

    public function test_restock_is_shut_until_the_branch_has_billed_thirty_percent_of_its_limit(): void
    {
        BranchOrderService::$restockRule = true;   // the rule as it works when it is switched on again
        $this->branch->update(['order_limit' => 150000]);
        $login = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => 'LJT01']);
        $login->assignRole('distributor');
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);
        $invoice = $this->redeem($this->qr('QRR1', 11845), 1);

        $bill = fn (string $no, float $amount) => DB::table('sales_invoices')->insert(['invoice_no' => $no, 'date' => now()->toDateString(),
            'customer_member_id' => $this->member->id, 'customer_name' => 'Buyer', 'branch_id' => $this->branch->id, 'grand_total' => $amount,
            'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);

        $bill('INV-T-1', 15000);   // 15,000 of the 60,000 needed
        BranchOrderService::forgetRestockHolds();
        $hold = BranchOrderService::restockHold($this->branch->id);
        $this->assertEquals(60000.0, $hold['need']);     // 40 % of 1,50,000 (board 2026-12-07; 30 % then 20 % before)
        $this->assertEquals(15000.0, $hold['billed']);
        try {
            app(BranchOrderService::class)->createFromRedemption($invoice, $this->admin->id);
            $this->fail('restock raised below 40 %');
        } catch (HttpException $e) {
            $this->assertStringContainsString('Restock opens once this branch has billed', $e->getMessage());
        }

        $bill('INV-T-2', 45000);   // 60,000 billed — the 40 % is reached
        BranchOrderService::forgetRestockHolds();
        $this->assertNull(BranchOrderService::restockHold($this->branch->id));
        $order = app(BranchOrderService::class)->createFromRedemption($invoice, $this->admin->id);
        $this->assertSame('pending', $order->status);

        // 2026-12-06: the bill that opened the lock is cancelled after the order was raised →
        // the rule is checked again at approval
        DB::table('sales_invoices')->where('invoice_no', 'INV-T-2')->update(['status' => 'cancelled', 'cancelled_at' => now()]);
        try {
            app(BranchOrderService::class)->approve($order->fresh(), $this->admin->id);
            $this->fail('restock approved after the bill was cancelled');
        } catch (HttpException $e) {
            $this->assertStringContainsString('Restock opens once this branch has billed', $e->getMessage());
        }
        $this->assertSame('pending', $order->fresh()->status);

        // Head Office and a branch with no limit on record are never held
        $this->assertNull(BranchOrderService::restockHold($this->hq->id));
        $free = Branch::create(['name' => 'No limit', 'country' => 'IN', 'level' => 'reseller', 'is_active' => true]);
        $this->assertNull(BranchOrderService::restockHold($free->id));
    }

    // ---- item 3 ----

    protected function plantQrCode(RedeemableQr $qr, int $pieces, string $code = '123456'): void
    {
        Cache::put('sales-return-code:' . $this->branch->id . ':' . $this->member->id, [
            'hash' => Hash::make($code), 'for' => 'QR:' . $qr->id . '|' . $this->coin->id . 'x' . $pieces, 'attempts' => 0,
        ], now()->addMinutes(10));
    }

    public function test_a_pending_qr_is_taken_back_for_cash_stock_without_coins(): void
    {
        $svc = app(SalesReturnService::class);
        $qr = $this->qr('QRS1', 11000);
        $key = 'QR:' . $qr->id;

        // offered under "Branch bill number", and its holder is found by the distributor search
        $this->assertArrayHasKey($key, $svc->pendingQrOptions($this->member->id, $this->branch->id));
        $this->assertTrue($svc->billedMembers($this->branch->id)->whereKey($this->member->id)->exists());
        $this->assertSame($qr->id, SalesReturnService::qrIdFromBill($key));
        $this->assertNull(SalesReturnService::qrIdFromBill('INV-RB-0001'));

        // invoice 11,845 − making + wastage 1,500 − GST 345 = 10,000 metal; 845 is over the QR worth → 9,155
        $quote = $svc->quoteQr($qr->id, $this->branch->id, [['catalog_product_id' => $this->coin->id, 'quantity' => 1]]);
        $this->assertTrue($quote['ok']);
        $this->assertEquals([11845.0, 1500.0, 345.0, 845.0, 9155.0], [$quote['grand'], $quote['charges'], $quote['gst'], $quote['excess'], $quote['credit']]);

        $data = ['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'qr_id' => $qr->id,
            'lines' => [['catalog_product_id' => $this->coin->id, 'quantity' => 1]], 'otp_code' => '123456'];
        try {
            $svc->createFromQr($data);
            $this->fail('saved without a code');
        } catch (HttpException $e) {
            $this->assertStringContainsString('send the code first', $e->getMessage());
        }
        $svc->sendQrCode($this->branch->id, $this->member->id, $qr->id, $data['lines']);
        $this->assertSame(1, $this->member->notifications()->count());

        $this->plantQrCode($qr, 1);
        $return = $svc->createFromQr($data);

        // the branch holds no coin at all — none was needed, none moved
        $this->assertSame(0, Stock::where('catalog_product_id', $this->coin->id)->count());
        $this->assertSame(SalesReturn::STATUS_CASH_STOCK, $return->status);
        $this->assertEquals(0.0, (float) $return->convenience_charge);      // no PCR amount on a QR
        // 2026-12-06: the holder does not run this branch → straight into the holder's cash wallet;
        // the branch gains no cash stock and has nobody left to pay
        $this->assertEquals(0.0, $this->cashStock());
        $this->assertNull($return->cash_stock_credit);
        $this->assertEquals(9155.0, (float) \App\Models\MemberWallet::find($this->member->id)->cash_balance);
        $this->assertEquals(9155.0, (float) $return->disbursed_amount);
        $this->assertEquals(0.0, SalesReturnService::payable($return->fresh()));
        $this->assertFalse(SalesReturnService::awaitsDisbursal($return->fresh()));

        // the invoice is on record, cancelled; the QR is used; no margin was paid
        $invoice = RedemptionInvoice::withTrashed()->findOrFail($return->redemption_invoice_id);
        $this->assertTrue($invoice->trashed());
        $this->assertSame($return->bill_no, $invoice->invoice_no);
        $this->assertEquals(11845.0, (float) $invoice->grand_total);
        $this->assertSame('redeemed', $qr->fresh()->status);
        $this->assertSame(0, ResellerCommission::count());
        $this->assertArrayNotHasKey($key, $svc->pendingQrOptions($this->member->id, $this->branch->id));

        // it cannot be taken back, or redeemed, a second time
        $this->plantQrCode($qr, 1);
        try {
            $svc->createFromQr($data);
            $this->fail('taken back twice');
        } catch (HttpException $e) {
            $this->assertStringContainsString('only a pending QR', $e->getMessage());
        }
    }

    protected function dealerLogin(string $memberCode = 'LJT01', string $email = 'dealer@example.test'): User
    {
        $login = User::forceCreate(['name' => 'Dealer', 'email' => $email, 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => $memberCode]);
        $login->assignRole('distributor');

        return $login;
    }

    /** 2026-12-06: a dealer login cannot turn a QR into value on its own word — Head Office approves. */
    public function test_a_dealers_qr_take_back_waits_for_head_office_and_his_own_qr_goes_to_cash_stock(): void
    {
        $svc = app(SalesReturnService::class);
        $dealer = $this->dealerLogin();          // the QR's holder runs this branch
        $qr = $this->qr('QRD1', 11000);
        $data = ['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'qr_id' => $qr->id, 'otp_code' => '123456', 'created_by' => $dealer->id];

        $this->plantQrCode($qr, 1);
        $return = $svc->createFromQr($data);
        $this->assertSame(SalesReturn::STATUS_QR_APPROVAL, $return->status);
        $this->assertEquals(9155.0, (float) $return->total_value);
        // nothing has happened yet
        $this->assertSame('pending', $qr->fresh()->status);
        $this->assertSame(0, RedemptionInvoice::withTrashed()->count());
        $this->assertEquals(0.0, $this->cashStock());
        $this->assertEquals(0.0, SalesReturnService::payable($return));

        // not twice, and not approved by the dealer himself
        $this->plantQrCode($qr, 1);
        try {
            $svc->createFromQr($data);
            $this->fail('the same QR was put on a second return');
        } catch (HttpException $e) {
            $this->assertStringContainsString('awaiting Head Office approval', $e->getMessage());
        }
        try {
            $svc->approveQr($return, $dealer->id);
            $this->fail('a dealer approved his own take-back');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame('pending', $qr->fresh()->status);

        $return = $svc->approveQr($return, $this->admin->id)->fresh();
        $this->assertSame(SalesReturn::STATUS_CASH_STOCK, $return->status);
        $this->assertSame('redeemed', $qr->fresh()->status);
        $this->assertEquals(9155.0, $this->cashStock());
        $this->assertEquals(9155.0, (float) $return->cash_stock_credit);
        $taken = RedemptionInvoice::withTrashed()->findOrFail($return->redemption_invoice_id);
        $this->assertTrue($taken->trashed());
        try {   // user 2026-12-16: a QR taken back on Sales Returns is never restocked
            app(BranchOrderService::class)->createFromRedemption($taken);
            $this->fail('a QR taken back on Sales Returns was restocked');
        } catch (HttpException $e) {
            $this->assertSame(RedemptionInvoice::NO_STOCK_GIVEN, $e->getMessage());
        }
        // his own QR: the cash stock is all he gets — "Pay distributor" is not offered on top
        $this->assertEquals(0.0, SalesReturnService::payable($return));
        $this->assertNull(\App\Models\MemberWallet::find($this->member->id));
        try {
            $svc->approveQr($return, $this->admin->id);
            $this->fail('approved twice');
        } catch (HttpException $e) {
            $this->assertStringContainsString('not awaiting approval', $e->getMessage());
        }
    }

    /**
     * Lord's board, relayed by the user 2026-12-07: a Dealer, a Reseller and an Area Distributor handle
     * the settlement QR of a contract THEY billed on Sales Returns — the 2026-11-25 "takes no part in a
     * settlement" switch no longer shuts that page. Head Office still approves; Redeem QR stays shut.
     */
    public function test_a_reseller_and_an_area_distributor_take_back_the_settlement_qr_they_billed(): void
    {
        foreach ([5, 6, 8] as $hid) {      // Settlement access OFF for Reseller, Sub Dealer, Area Distributor
            Plan::create(['code' => 'DS' . $hid, 'name' => ['en' => 'Dealership ' . $hid], 'plan_type' => 2, 'type' => 'digital', 'hid' => $hid,
                'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true, 'settlement_enabled' => false]);
        }
        $svc = app(SalesReturnService::class);
        $dealer = $this->dealerLogin('LJT99');
        $elsewhere = Branch::create(['name' => 'Elsewhere', 'country' => 'IN', 'level' => 'reseller', 'is_active' => true]);

        foreach (['reseller' => 'QRLVL1', 'area_dealer' => 'QRLVL2', 'taluk' => 'QRLVL3'] as $level => $code) {
            $this->branch->update(['level' => $level]);
            $this->assertSame($level !== 'taluk', in_array($level, Branch::noSettlementLevels(), true));
            // issued from the Settlements page: locked to Head Office, because the billing branch does not settle
            $qr = $this->qr($code, 11000, ['kind' => 'settlement', 'only_branch_id' => $level === 'taluk' ? $this->branch->id : $this->hq->id]);
            $key = 'QR:' . $qr->id;

            $this->assertArrayHasKey($key, $svc->pendingQrOptions($this->member->id, $this->branch->id), $level);
            $this->assertArrayHasKey($key, $svc->pendingQrOptions($this->member->id, $this->hq->id), $level);
            $this->assertArrayNotHasKey($key, $svc->pendingQrOptions($this->member->id, $elsewhere->id), $level);   // not a branch that did not bill it

            $this->plantQrCode($qr, 1);
            $return = $svc->createFromQr(['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'qr_id' => $qr->id,
                'otp_code' => '123456', 'created_by' => $dealer->id]);
            $this->assertSame(SalesReturn::STATUS_QR_APPROVAL, $return->status, $level);
            $this->assertSame('pending', $qr->fresh()->status);

            $before = (float) (\App\Models\MemberWallet::find($this->member->id)->cash_balance ?? 0);
            $svc->approveQr($return, $this->admin->id);
            $this->assertSame('redeemed', $qr->fresh()->status, $level);
            $this->assertEquals(9155.0, (float) \App\Models\MemberWallet::find($this->member->id)->cash_balance - $before, $level);

            // Redeem QR stays shut for it at that branch
            try {
                app(RedemptionService::class)->lookup($this->qr($code . 'X', 11000, ['kind' => 'settlement', 'only_branch_id' => $this->hq->id])->qr_code, $elsewhere->id);
                $this->fail('another branch reached a settlement QR');
            } catch (HttpException) {
            }
        }
    }

    /** User 2026-12-07: an Area Distributor cannot raise a restock order, so it redeems no invoice QR for stock. */
    public function test_an_area_distributor_does_not_redeem_an_invoice_qr_for_stock(): void
    {
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);
        $qr = $this->qr('QRAREA1', 11845);
        $this->branch->update(['level' => 'area_dealer']);

        \Livewire\Livewire::test(\App\Filament\Pages\RedeemQr::class)
            ->set('data.qr_code', 'QRAREA1')->set('data.branch_id', $this->branch->id)
            ->call('fetch')
            ->assertSet('ctx', null)
            ->assertNotified('Cannot redeem this QR here');
        try {
            $this->redeem($qr, 1);
            $this->fail('an Area Distributor redeemed a QR for stock');
        } catch (HttpException $e) {
            $this->assertStringContainsString('Area Distributor branch does not redeem', $e->getMessage());
        }
        $this->assertSame('pending', $qr->fresh()->status);
        $this->assertEquals(10.0, (float) Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $this->coin->id)->value('quantity'));

        // user 2026-12-07: "G10 allow, no restriction" — a gold / silver purchase bill (Mode A) is not held back
        $this->assertNull(app(RedemptionService::class)->stockRedeemBlock($this->branch->id, 'A'));
        $this->assertNotNull(app(RedemptionService::class)->stockRedeemBlock($this->branch->id, 'B'));

        // the same QR at a dealer branch (and every other level) is redeemed as always
        $this->branch->update(['level' => 'reseller']);
        $this->assertSame('redeemed', tap($this->redeem($qr, 1), fn () => null)->qr->fresh()->status);
    }

    public function test_a_dealer_taking_back_another_distributors_qr_pays_that_distributor_and_a_rejection_moves_nothing(): void
    {
        $svc = app(SalesReturnService::class);
        $dealer = $this->dealerLogin('LJT99');   // the dealer is somebody else
        $qr = $this->qr('QRD2', 11000);
        $data = ['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'qr_id' => $qr->id, 'otp_code' => '123456', 'created_by' => $dealer->id];

        // rejected: the QR stays pending and can be put on a return again
        $this->plantQrCode($qr, 1);
        $rejected = $svc->createFromQr($data);
        try {
            $svc->rejectQr($rejected, $dealer->id, 'no');
            $this->fail('a dealer rejected');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $svc->rejectQr($rejected, $this->admin->id, 'Not the holder');
        $this->assertSame(SalesReturn::STATUS_CANCELLED, $rejected->fresh()->status);
        $this->assertStringContainsString('Not the holder', $rejected->fresh()->notes);
        $this->assertSame('pending', $qr->fresh()->status);
        $this->assertSame(0, RedemptionInvoice::withTrashed()->count());

        $this->plantQrCode($qr, 1);
        $return = $svc->approveQr($svc->createFromQr($data), $this->admin->id)->fresh();
        // the value never touches the branch: the distributor is paid, the dealer keeps nothing
        $this->assertEquals(0.0, $this->cashStock());
        $this->assertEquals(0.0, (float) $this->branch->fresh()->digi_cash_balance);
        $this->assertEquals(9155.0, (float) \App\Models\MemberWallet::find($this->member->id)->cash_balance);
        $this->assertEquals(0.0, SalesReturnService::payable($return));
        $this->assertSame('redeemed', $qr->fresh()->status);

        // a QR redeemed while the return waited cannot be approved any more
        $qr2 = $this->qr('QRD3', 11000);
        $this->plantQrCode($qr2, 1);
        $late = $svc->createFromQr(['qr_id' => $qr2->id] + $data);
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 5]);
        try {   // board 2026-12-09: while it waits for Head Office the QR is not redeemed on Redeem QR
            $this->redeem($qr2, 1);
            $this->fail('a QR awaiting approval was redeemed');
        } catch (HttpException $e) {
            $this->assertStringContainsString('awaiting Head Office approval', $e->getMessage());
        }
        $qr2->update(['status' => 'redeemed']);   // used some other way meanwhile
        try {
            $svc->approveQr($late, $this->admin->id);
            $this->fail('approved a QR that was redeemed meanwhile');
        } catch (HttpException $e) {
            $this->assertStringContainsString('no longer pending', $e->getMessage());
        }
    }

    public function test_a_dealer_opens_only_his_own_branchs_redemption_invoice(): void
    {
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 5]);
        $invoice = $this->redeem($this->qr('QRP1', 11845), 1);
        $elsewhere = Branch::create(['name' => 'Elsewhere', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
        $stranger = User::forceCreate(['name' => 'Stranger', 'email' => 'stranger@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $elsewhere->id, 'member_code' => 'LJT77']);
        $stranger->assignRole('distributor');

        $this->actingAs($stranger)->get(route('redemption.pdf', $invoice))->assertForbidden();
        $this->actingAs($this->dealerLogin('LJT55'))->get(route('redemption.pdf', $invoice))->assertOk();
        $this->actingAs($this->admin)->get(route('redemption.pdf', $invoice))->assertOk();
    }

    public function test_auto_cart_covers_the_qr_with_the_biggest_coins_first(): void
    {
        $svc = app(SalesReturnService::class);
        $mg = CatalogProduct::create(['code' => 'G100', 'name' => ['en' => '100 mg Gold'], 'material' => 'gold', 'default_weight' => 0.1,
            'gm_margin' => 50, 'making_charge_pct' => 10, 'wastage_charge_pct' => 5, 'hallmark_charge' => 0, 'gst_pct' => 3, 'is_active' => true]);
        CatalogProduct::create(['code' => 'S10', 'name' => ['en' => '10 g Silver'], 'material' => 'silver', 'default_weight' => 10,
            'making_charge_pct' => 10, 'wastage_charge_pct' => 5, 'gst_pct' => 3, 'is_active' => true]);

        $half = CatalogProduct::create(['code' => 'G500', 'name' => ['en' => '500 mg Gold'], 'material' => 'gold', 'default_weight' => 0.5,
            'gm_margin' => 50, 'making_charge_pct' => 10, 'wastage_charge_pct' => 5, 'hallmark_charge' => 0, 'gst_pct' => 3, 'is_active' => true]);
        CatalogProduct::create(['code' => 'G50', 'name' => ['en' => '50 g Gold'], 'material' => 'gold', 'default_weight' => 50,
            'gm_margin' => 50, 'making_charge_pct' => 10, 'wastage_charge_pct' => 5, 'hallmark_charge' => 0, 'gst_pct' => 3, 'is_active' => true]);

        // board 2026-12-07 (second ruling): the 1 g … 8 g coins first, never a bar; the coins below 1 g only
        // finish the cart. 1 g = 11,845, 500 mg = 5,922.50, 100 mg = 1,184.50: worth 30,000 → 2 × 1 g (23,690),
        // then 6,310 is left → 1 × 500 mg + 1 × 100 mg (7,107) — not 2 × 500 mg, not 6 × 100 mg
        $qr = $this->qr('QRA1', 30000);
        $cart = $svc->autoCart($qr->id, $this->branch->id);
        $this->assertEquals([$this->coin->id => 2, $half->id => 1, $mg->id => 1], collect($cart)->pluck('quantity', 'catalog_product_id')->all());
        $quote = $svc->quoteQr($qr->id, $this->branch->id, $cart);
        $this->assertTrue($quote['ok']);
        $this->assertLessThan(1184.5, $quote['excess']);   // never a whole 100 mg coin over

        // a worth the small coins alone would cover still takes the 1 g coin first: 13,000 → 1 × 1 g + 1 × 100 mg
        $this->assertEquals([$this->coin->id => 1, $mg->id => 1],
            collect($svc->autoCart($this->qr('QRA3', 13000)->id, $this->branch->id))->pluck('quantity', 'catalog_product_id')->all());

        // an exact worth takes no extra coin
        $this->assertEquals([$this->coin->id => 1], collect($svc->autoCart($this->qr('QRA2', 11845)->id, $this->branch->id))->pluck('quantity', 'catalog_product_id')->all());
    }

    /** Board 2026-12-16: ₹25,000 at ₹12,025/g is 2 × 1 g, not 1 × 1 g + 7 × 100 mg — the small coins carry dearer making / wastage. */
    public function test_auto_cart_finishes_with_the_coins_of_the_least_charges(): void
    {
        LiveRate::query()->update(['gold' => 12025]);
        $this->coin->update(['making_charge_pct' => 2.5, 'wastage_charge_pct' => 2.5]);
        $ids = [];
        foreach (['0.1' => 20, '0.3' => 15, '0.5' => 10] as $g => $pct) {
            $ids[$g] = CatalogProduct::create(['code' => 'M' . $g, 'name' => ['en' => $g . ' g Gold'], 'material' => 'gold', 'default_weight' => $g,
                'making_charge_pct' => $pct, 'wastage_charge_pct' => $pct, 'hallmark_charge' => 0, 'gst_pct' => 3, 'is_active' => true])->id;
        }
        $svc = app(SalesReturnService::class);
        $cart = function (string $code, float $worth) use ($svc) {
            $qr = $this->qr($code, $worth);
            $rows = $svc->autoCart($qr->id, $this->branch->id);

            return [collect($rows)->pluck('quantity', 'catalog_product_id')->all(), $svc->quoteQr($qr->id, $this->branch->id, $rows)];
        };

        [$rows, $quote] = $cart('QRC1', 25000);
        $this->assertEquals([$this->coin->id => 2], $rows);
        $this->assertEqualsWithDelta(23039.92, $quote['credit'], 0.02);   // it was 20,299.41

        // a small remainder still takes the small coin that is cheaper than one more gram
        [$rows] = $cart('QRC2', 17000);   // charges + GST: 1 g 980.04, 500 mg 1,418.95, 300 mg 1,222.94, 100 mg 531.51
        $this->assertEquals([$this->coin->id => 2], $rows);
        [$rows] = $cart('QRC3', 14000);
        $this->assertEquals([$this->coin->id => 1, $ids['0.1'] => 1], $rows);
    }

    public function test_the_coins_must_cover_the_qr_and_the_qr_must_be_the_distributors(): void
    {
        $svc = app(SalesReturnService::class);
        $qr = $this->qr('QRS2', 20000);
        $one = [['catalog_product_id' => $this->coin->id, 'quantity' => 1]];

        $this->assertFalse($svc->quoteQr($qr->id, $this->branch->id, $one)['ok']);   // 11,845 < 20,000
        $this->plantQrCode($qr, 1);
        try {
            $svc->createFromQr(['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'qr_id' => $qr->id, 'lines' => $one, 'otp_code' => '123456']);
            $this->fail('saved with the coins the form sent');
        } catch (HttpException $e) {
            // the server bills the auto cart (2 coins), never what the form sent — a code for 1 coin does not fit
            $this->assertStringContainsString('changed after the code was sent', $e->getMessage());
        }

        $other = Member::forceCreate(['member_code' => 'LJT02', 'name' => 'Other', 'phone' => '9000000002', 'joined_on' => '2026-01-01',
            'placement' => 'level', 'status' => 'active', 'rank_id' => $this->member->rank_id]);
        try {
            $svc->createFromQr(['branch_id' => $this->branch->id, 'member_id' => $other->id, 'qr_id' => $qr->id, 'lines' => $one, 'otp_code' => '123456']);
            $this->fail('another distributor\'s QR was taken back');
        } catch (HttpException $e) {
            $this->assertStringContainsString('does not belong', $e->getMessage());
        }
        $this->assertSame('pending', $qr->fresh()->status);
        $this->assertSame(0, SalesReturn::count());
    }

    public function test_a_settlement_qr_is_priced_at_the_day_its_settlement_closed(): void
    {
        LiveRate::query()->delete();
        LiveRate::create(['country' => 'IN', 'gold' => 8000, 'silver' => 90, 'diamond' => 0, 'source' => 'manual', 'effective_at' => '2026-10-10 10:00:00']);
        LiveRate::create(['country' => 'IN', 'gold' => 10000, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);
        $qr = $this->qr('QRS3', 9000, ['kind' => 'settlement']);
        DB::table('redeemable_qrs')->where('id', $qr->id)->update(['created_at' => '2026-10-12 12:00:00']);

        $rate = app(RedemptionService::class)->rateForCashReturn($qr->fresh(), 'IN');
        $this->assertEquals(8000.0, (float) $rate->gold);

        // board 2026-12-07: not the day the settlement was generated — the day the CONTRACT ENDED
        LiveRate::create(['country' => 'IN', 'gold' => 7000, 'silver' => 80, 'diamond' => 0, 'source' => 'manual', 'effective_at' => '2026-10-01 10:00:00']);
        $contract = \App\Models\MemberContract::forceCreate(['contract_no' => 'C-1', 'bond_id' => $qr->bond_id, 'member_id' => $this->member->id,
            'plan_id' => $qr->bond->plan_id, 'branch_id' => $this->branch->id, 'invoice_no' => 'INV-QRS3', 'amount' => 9000,
            'start_date' => '2025-10-05', 'end_date' => '2026-10-05', 'status' => 'closed', 'source' => 'system']);
        $this->assertSame('2026-10-05', app(RedemptionService::class)->cashReturnDay($qr->fresh())->toDateString());
        $this->assertEquals(7000.0, (float) app(RedemptionService::class)->rateForCashReturn($qr->fresh(), 'IN')->gold);
        // a contract settled BEFORE its end date: no price of a day still to come — the day the QR was issued
        $contract->update(['end_date' => '2027-01-01']);
        $this->assertSame('2026-10-12', app(RedemptionService::class)->cashReturnDay($qr->fresh())->toDateString());
        // with no price history, the price the QRs of that day were frozen at is used
        $contract->update(['end_date' => '2026-09-20']);
        LiveRate::where('effective_at', '<', '2026-10-10')->delete();
        DB::table('live_rate_history')->delete();
        $this->qr('QRS4', 5000, ['qr_mode' => 'gold', 'frozen_rate' => 6500, 'priced_on' => '2026-09-19']);
        $this->assertEquals(6500.0, (float) app(RedemptionService::class)->rateForCashReturn($qr->fresh(), 'IN')->gold);
        $this->assertEquals(10000.0, (float) app(RedemptionService::class)->rateFor($qr->fresh(), 'IN')->gold);   // Redeem QR itself is unchanged
    }

    // ---- item 1 ----

    public function test_a_dealer_tops_up_from_twenty_percent_of_the_minimum_of_their_own_scheme(): void
    {
        $taluk = Plan::create(['code' => 'P203', 'name' => ['en' => 'Taluka Dealership'], 'plan_type' => 1, 'type' => 'digital', 'hid' => 4,
            'min_value' => 500000, 'allocation_bv' => 100, 'is_active' => true]);
        Plan::create(['code' => 'P204', 'name' => ['en' => 'District Dealership'], 'plan_type' => 1, 'type' => 'digital', 'hid' => 3,
            'min_value' => 2500000, 'allocation_bv' => 100, 'is_active' => true]);
        $svc = app(DealershipService::class);

        // a member with no branch and no dealer contract is not a dealer
        $this->assertNull($svc->topUpPlan($this->member));

        $login = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => 'LJT01']);
        $login->assignRole('distributor');
        $this->assertSame($taluk->id, $svc->topUpPlan($this->member)?->id);
        $this->assertEquals(100000.0, DealershipService::topUpMinimum($taluk));

        $this->assertTrue($svc->isTopUp($this->member, $taluk, 100000));
        $this->assertTrue($svc->isTopUp($this->member, $taluk, 250000));
        $this->assertFalse($svc->isTopUp($this->member, $taluk, 99999));     // below 20 %
        $this->assertFalse($svc->isTopUp($this->member, $taluk, 500000));    // a full bill is not a top-up

        // the Sales page offers the scheme for a ₹1,00,000 cart to this dealer only
        $options = new \ReflectionMethod(\App\Filament\Pages\Sales::class, 'planOptions');
        $cart = [['catalog_product_id' => $this->cash->id, 'material' => 'cash', 'weight' => 100000, 'rate' => 1]];
        $this->assertArrayHasKey($taluk->id, $options->invoke(null, $cart, $this->branch->id, $this->member->id));
        $this->assertStringContainsString('Dealer top-up', $options->invoke(null, $cart, $this->branch->id, $this->member->id)[$taluk->id]);
        $this->assertArrayNotHasKey($taluk->id, $options->invoke(null, $cart, $this->branch->id, null));
    }

    public function test_a_top_up_is_an_ordinary_bill_with_its_own_contract_and_raises_the_bv(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $plan = Plan::create(['code' => 'PTOPX', 'name' => ['en' => 'Taluka Dealership'], 'plan_type' => 1, 'type' => 'digital', 'hid' => 4,
            'min_value' => 500000, 'allocation_bv' => 100, 'allocation' => 75, 'validity_months' => 24, 'cbc_value' => 0, 'cbc_count' => 0,
            'ic_schedule' => [], 'level_schedule' => [], 'level_depth' => 0, 'level_com_duration' => 24, 'billing_margin' => 0, 'is_active' => true]);
        Plan::where('hid', 4)->whereKeyNot($plan->id)->update(['is_active' => false]);
        $login = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => 'LJT01']);
        $login->assignRole('distributor');
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->cash->id, 'quantity' => 1000000]);
        $bvBefore = (float) $this->member->fresh()->bv;

        $bill = fn (float $amount) => app(\App\Services\SalesService::class)->generateInvoice([
            'branch_id' => $this->branch->id, 'plan_id' => $plan->id, 'customer' => ['member_id' => $this->member->id],
            'cart' => [['catalog_product_id' => $this->cash->id, 'material' => 'cash', 'weight' => $amount, 'rate' => 1, 'net_total' => $amount, 'grand_total' => $amount]],
        ]);

        $first = $bill(100000);
        $second = $bill(150000);   // not once only
        $this->assertSame(\App\Services\SalesService::REMARK_TOP_UP, $first->fresh()->remarks);
        $this->assertSame(\App\Services\SalesService::REMARK_TOP_UP, $second->fresh()->remarks);
        $this->assertSame(2, Bond::where('member_id', $this->member->id)->where('plan_id', $plan->id)->count());   // a contract each
        $this->assertEquals($bvBefore + 250000, (float) $this->member->fresh()->bv);
        $this->assertSame('taluk', $this->branch->fresh()->level);

        $this->assertSame('SALES', $bill(500000)->fresh()->remarks);   // a full bill stays a sale
    }

    /** User 2026-12-06: pay mode "Cash wallet" — the whole bill out of the distributor's cash wallet. */
    public function test_a_bill_is_paid_from_the_distributors_cash_wallet_and_returned_on_cancel(): void
    {
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $plan = Plan::create(['code' => 'PWALX', 'name' => ['en' => 'Wallet plan'], 'plan_type' => 1, 'type' => 'digital', 'min_value' => 0,
            'allocation_bv' => 100, 'allocation' => 75, 'validity_months' => 24, 'cbc_value' => 0, 'cbc_count' => 0,
            'ic_schedule' => [], 'level_schedule' => [], 'level_depth' => 0, 'level_com_duration' => 24, 'billing_margin' => 0, 'is_active' => true]);
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->cash->id, 'quantity' => 1000000]);
        \App\Models\MemberWallet::create(['member_id' => $this->member->id, 'cash_balance' => 15000]);
        $wallet = fn () => (float) \App\Models\MemberWallet::find($this->member->id)->cash_balance;
        $digi = fn () => (float) $this->branch->fresh()->digi_cash_balance;

        $plant = fn (float $amount) => Cache::put('wallet-pay-code:' . $this->branch->id . ':' . $this->member->id,
            ['hash' => Hash::make('654321'), 'amount' => $amount, 'attempts' => 0], now()->addMinutes(10));
        $bill = fn (float $amount, array $customer, ?string $code = '654321') => app(\App\Services\SalesService::class)->generateInvoice([
            'branch_id' => $this->branch->id, 'plan_id' => $plan->id, 'customer' => $customer, 'payment_type' => 'wallet', 'wallet_code' => $code,
            'cart' => [['catalog_product_id' => $this->cash->id, 'material' => 'cash', 'weight' => $amount, 'rate' => 1, 'net_total' => $amount, 'grand_total' => $amount]],
        ]);
        $refused = function (float $amount, array $customer, string $why) use ($bill) {
            try {
                $bill($amount, $customer);
                $this->fail('billed: ' . $why);
            } catch (HttpException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        };

        // nothing leaves the wallet without the distributor's code, and the code is for ONE amount
        $refused(10000, ['member_id' => $this->member->id], 'send the code first');
        $plant(5000);
        $refused(10000, ['member_id' => $this->member->id], 'amount changed after the code was sent');
        $plant(10000);
        try {
            $bill(10000, ['member_id' => $this->member->id], '000000');
            $this->fail('billed with a wrong code');
        } catch (HttpException $e) {
            $this->assertStringContainsString('Wrong cash wallet code', $e->getMessage());
        }
        app(\App\Services\SalesService::class)->sendWalletCode($this->branch->id, $this->member->id, 10000);
        $this->assertSame(1, $this->member->notifications()->count());

        $plant(20000);
        $refused(20000, ['member_id' => $this->member->id], 'this bill needs');     // wallet too small — no part payment
        $plant(10000);
        $refused(1000, ['name' => 'New one', 'phone' => '9000000999', 'pan' => 'ABCDE1234F'], 'Enter the ID of the distributor whose cash wallet pays');
        $this->assertEquals(15000.0, $wallet());
        $this->assertSame(0, \App\Models\SalesInvoice::count());

        $invoice = $bill(10000, ['member_id' => $this->member->id]);
        $this->assertSame('wallet', $invoice->fresh()->payment_type);
        $this->assertEquals(10000.0, (float) $invoice->fresh()->wallet_paid);
        $this->assertEquals(5000.0, $wallet());
        // user 2026-12-06: only the wallet pays — the dealer's cash stock is NOT deducted as well,
        // and so nothing is owed to the branch Digi cash either
        $this->assertEquals(1000000.0, $this->cashStock());
        $this->assertEquals(0.0, $digi());
        $this->assertSame(1, Bond::where('invoice_no', $invoice->invoice_no)->count());   // an ordinary bill

        app(\App\Services\SalesCancelService::class)->cancel($invoice->fresh(), $this->admin->id, 'test', false, ['force' => true]);
        $this->assertEquals(15000.0, $wallet());
        $this->assertEquals(0.0, $digi());
        $this->assertEquals(1000000.0, $this->cashStock());   // none was taken, none is put back

        // a branch with NO cash stock at all bills from the wallet too — and cannot bill for cash
        Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $this->cash->id)->update(['quantity' => 0]);
        $plant(5000);
        $second = $bill(5000, ['member_id' => $this->member->id]);
        $this->assertEquals(10000.0, $wallet());
        $this->assertEquals(0.0, $this->cashStock());
        try {
            app(\App\Services\SalesService::class)->generateInvoice(['branch_id' => $this->branch->id, 'plan_id' => $plan->id,
                'customer' => ['member_id' => $this->member->id], 'payment_type' => 'cash',
                'cart' => [['catalog_product_id' => $this->cash->id, 'material' => 'cash', 'weight' => 5000, 'rate' => 1, 'net_total' => 5000, 'grand_total' => 5000]]]);
            $this->fail('a cash bill without cash stock');
        } catch (HttpException $e) {
            $this->assertStringContainsString('Not enough stock', $e->getMessage());
        }
        app(\App\Services\SalesCancelService::class)->cancel($second->fresh(), $this->admin->id, 'test');
        $this->assertEquals(15000.0, $wallet());
        $this->assertEquals(0.0, $this->cashStock());

        // Board 2026-12-07: a distributor spends the wallet on SOMEBODY ELSE's bill — with their own code
        $other = Member::forceCreate(['member_code' => 'LJT02', 'name' => 'Other', 'phone' => '9000000002', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $this->member->rank_id]);
        $for = fn (array $extra) => app(\App\Services\SalesService::class)->generateInvoice($extra + ['branch_id' => $this->branch->id, 'plan_id' => $plan->id,
            'customer' => ['member_id' => $other->id], 'payment_type' => 'wallet', 'wallet_code' => '654321',
            'cart' => [['catalog_product_id' => $this->cash->id, 'material' => 'cash', 'weight' => 4000, 'rate' => 1, 'net_total' => 4000, 'grand_total' => 4000]]]);
        $plant(4000);   // the code is the wallet HOLDER's
        try {
            $for(['wallet_member_code' => 'NOBODY']);
            $this->fail('billed on an unknown wallet');
        } catch (HttpException $e) {
            $this->assertStringContainsString('No distributor has the ID', $e->getMessage());
        }
        try {
            $for([]);   // no ID typed: the customer's own wallet — it is empty and has no code
            $this->fail('billed on the customer\'s empty wallet');
        } catch (HttpException $e) {
            $this->assertStringContainsString('send the code first', $e->getMessage());
        }
        $paid = $for(['wallet_member_code' => 'ljt01'])->fresh();
        $this->assertSame($other->id, (int) $paid->customer_member_id);
        $this->assertSame($this->member->id, (int) $paid->wallet_member_id);
        $this->assertEquals(11000.0, $wallet());
        $this->assertNull(\App\Models\MemberWallet::find($other->id));
        // a wallet too small is refused
        $plant(50000);
        try {
            app(\App\Services\SalesService::class)->generateInvoice(['branch_id' => $this->branch->id, 'plan_id' => $plan->id, 'customer' => ['member_id' => $other->id],
                'payment_type' => 'wallet', 'wallet_code' => '654321', 'wallet_member_code' => 'LJT01',
                'cart' => [['catalog_product_id' => $this->cash->id, 'material' => 'cash', 'weight' => 50000, 'rate' => 1, 'net_total' => 50000, 'grand_total' => 50000]]]);
            $this->fail('billed over the wallet');
        } catch (HttpException $e) {
            $this->assertStringContainsString('this bill needs', $e->getMessage());
        }
        // cancelled: the money goes back to the wallet that paid, not to the customer
        app(\App\Services\SalesCancelService::class)->cancel($paid, $this->admin->id, 'test');
        $this->assertEquals(15000.0, $wallet());
        $this->assertNull(\App\Models\MemberWallet::find($other->id));
    }

    /** Board 2026-12-06: several items of one bill returned at once, each with its PCR amount, on one code. */
    public function test_several_items_of_one_bill_are_returned_together(): void
    {
        $svc = app(SalesReturnService::class);
        $mg = CatalogProduct::create(['code' => 'G100', 'name' => ['en' => '100 mg Gold'], 'material' => 'gold', 'default_weight' => 0.1,
            'gm_margin' => 50, 'making_charge_pct' => 10, 'wastage_charge_pct' => 5, 'hallmark_charge' => 0, 'gst_pct' => 3, 'is_active' => true]);
        $invoiceId = DB::table('sales_invoices')->insertGetId(['invoice_no' => 'OLD-77', 'date' => '2026-11-01', 'customer_member_id' => $this->member->id,
            'customer_name' => 'Buyer', 'branch_id' => $this->branch->id, 'grand_total' => 210000, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        // an old-system bill holds pieces: 100 mg × 10 and 1 g × 20, and some cash stock that is never returned
        DB::table('sale_lines')->insert([
            ['invoice_id' => $invoiceId, 'catalog_product_id' => $mg->id, 'material' => 'gold', 'description' => 'g', 'qty' => 10, 'rate' => 10000, 'line_total' => 10000],
            ['invoice_id' => $invoiceId, 'catalog_product_id' => $this->coin->id, 'material' => 'gold', 'description' => 'g', 'qty' => 20, 'rate' => 10000, 'line_total' => 200000],
            ['invoice_id' => $invoiceId, 'catalog_product_id' => $this->cash->id, 'material' => 'cash', 'description' => 'c', 'qty' => 500, 'rate' => 1, 'line_total' => 500],
        ]);

        $rows = $svc->billRows('OLD-77', $this->member->id, $this->branch->id);
        $this->assertEquals([$mg->id => '10', $this->coin->id => '20'], collect($rows)->pluck('left', 'catalog_product_id')->all());

        // 100 mg × 2 = 0.2 g and 1 g × 3 = 3 g → 3.2 g: 32,000 of gold + PCR ₹50 a gram = 160
        $lines = [['catalog_product_id' => $mg->id, 'quantity' => 2], ['catalog_product_id' => $this->coin->id, 'quantity' => 3]];
        $quote = $svc->quoteBill($lines);
        $this->assertEquals([3.2, 32000.0, 160.0, 32160.0], [$quote['grams'], $quote['value'], $quote['charge'], $quote['total']]);

        $data = ['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'bill_no' => 'OLD-77', 'lines' => $lines, 'otp_code' => '123456'];
        $refused = function (array $data, string $why) use ($svc) {
            try {
                $svc->createForBill($data);
                $this->fail('saved: ' . $why);
            } catch (HttpException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        };
        $refused($data, 'send the code first');
        $refused(['lines' => []] + $data, 'at least one item');
        $refused(['lines' => [['catalog_product_id' => $mg->id, 'quantity' => 11]]] + $data, 'left to return');
        $refused(['lines' => [['catalog_product_id' => $this->cash->id, 'quantity' => 100]]] + $data, 'not on bill');

        $svc->sendBillCode($this->branch->id, $this->member->id, 'OLD-77', $lines);
        $this->assertStringContainsString('2 × G100', $this->member->notifications()->latest()->first()->data['body']);
        // the code is for exactly these pieces
        $plant = fn (array $l) => Cache::put('sales-return-code:' . $this->branch->id . ':' . $this->member->id, ['hash' => Hash::make('123456'),
            'for' => 'OLD-77|' . implode(',', array_map(fn ($x) => $x['catalog_product_id'] . '|' . $x['quantity'], $l)), 'attempts' => 0], now()->addMinutes(10));
        $plant([['catalog_product_id' => $this->coin->id, 'quantity' => 3], ['catalog_product_id' => $mg->id, 'quantity' => 1]]);
        $refused($data, 'changed after the code was sent');
        $this->assertSame(0, SalesReturn::count());

        $plant([['catalog_product_id' => $this->coin->id, 'quantity' => 3], ['catalog_product_id' => $mg->id, 'quantity' => 2]]);
        $returns = $svc->createForBill($data);
        $this->assertCount(2, $returns);
        $this->assertEquals(32160.0, array_sum(array_map(fn ($r) => (float) $r->total_value, $returns)));
        $this->assertEquals(160.0, (float) SalesReturn::sum('convenience_charge'));
        $this->assertSame(2, SalesReturn::where('bill_no', 'OLD-77')->whereNotNull('otp_verified_at')->where('status', SalesReturn::STATUS_PENDING)->count());
        // what is left on the bill
        $this->assertEquals([$mg->id => '8', $this->coin->id => '17'],
            collect($svc->billRows('OLD-77', $this->member->id, $this->branch->id))->pluck('left', 'catalog_product_id')->all());
    }

    /** User 2026-12-06: a dealer login shows only the badges that are its own. */
    public function test_a_dealer_sees_no_head_office_badges(): void
    {
        \App\Models\StockReturn::forceCreate(['return_no' => 'STR-1', 'branch_id' => $this->hq->id, 'status' => 'pending']);
        \App\Models\Expense::forceCreate(['expense_no' => 'EXP-1', 'expense_date' => now()->toDateString(), 'category' => 'rent', 'title' => 'Rent', 'amount' => 100,
            'status' => \App\Models\Expense::SUBMITTED]);
        $this->assertSame('1', \App\Filament\Resources\StockReturnResource::getNavigationBadge());
        $this->assertSame('1', \App\Filament\Resources\ExpenseResource::getNavigationBadge());

        $this->actingAs($this->dealerLogin());
        foreach ([\App\Filament\Resources\StockReturnResource::class, \App\Filament\Resources\ExpenseResource::class,
            \App\Filament\Resources\LeaveRequestResource::class, \App\Filament\Resources\TaskSubmissionResource::class,
            \App\Filament\Resources\ContactMessageResource::class, \App\Filament\Resources\SupportThreadResource::class,
            \App\Filament\Resources\MemberContractResource::class] as $resource) {
            $this->assertNull($resource::getNavigationBadge(), $resource);
        }
        // its own pending return is still counted
        \App\Models\StockReturn::forceCreate(['return_no' => 'STR-2', 'branch_id' => $this->branch->id, 'status' => 'pending']);
        $this->assertSame('1', \App\Filament\Resources\StockReturnResource::getNavigationBadge());
    }

    /** User 2026-12-06: the invoice of a QR sales return is a RE-SALES INVOICE, with its own filter. */
    public function test_the_invoice_of_a_qr_sales_return_is_a_re_sales_invoice(): void
    {
        $qr = $this->qr('QRX1', 11000);
        $this->plantQrCode($qr, 1);
        $return = app(SalesReturnService::class)->createFromQr(['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'qr_id' => $qr->id, 'otp_code' => '123456']);
        $resale = RedemptionInvoice::withTrashed()->findOrFail($return->redemption_invoice_id);
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 5]);
        $plain = $this->redeem($this->qr('QRX2', 11845), 1);
        $cancelled = $this->redeem($this->qr('QRX3', 11845), 1);
        app(RedemptionCancelService::class)->cancel($cancelled, $this->admin->id, 'mistake');

        $this->assertTrue($resale->isResale());
        $this->assertFalse($plain->isResale());
        $this->get(route('redemption.pdf', $resale))->assertOk();
        \Livewire\Livewire::test(\App\Filament\Resources\RedemptionInvoiceResource\Pages\ListRedemptionInvoices::class)
            ->filterTable('branch_id', $this->branch->id)
            ->assertCanSeeTableRecords([$plain])->assertCanNotSeeTableRecords([$resale, $cancelled])
            ->filterTable('trashed', 'resale')->assertCanSeeTableRecords([$resale])->assertCanNotSeeTableRecords([$plain, $cancelled])
            ->filterTable('trashed', 'cancelled')->assertCanSeeTableRecords([$cancelled])->assertCanNotSeeTableRecords([$plain, $resale]);
    }

    // ---- items 4 and 5 ----

    public function test_the_returns_and_payout_tables_show_the_staff_phone_and_the_map_id(): void
    {
        $this->assertSame('0427000000', $this->branch->staffPhone());   // no staff record yet → the branch phone
        $login = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'phone' => '9876543210', 'password' => bcrypt('x'),
            'status' => 'active', 'branch_id' => $this->branch->id, 'member_code' => 'LJT01']);
        $login->assignRole('distributor');
        $branch = Branch::find($this->branch->id);
        $fresh = new \ReflectionProperty(Branch::class, 'staffMemo');
        $fresh->setValue(null, []);
        $this->assertSame('9876543210', $branch->staffPhone());
        $this->assertSame('LJT01', $branch->mapId());

        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->actingAs(User::where('email', 'admin@lordicl.com')->firstOrFail());
        $return = SalesReturn::create(['return_no' => 'SR-000001', 'branch_id' => $this->branch->id, 'member_id' => $this->member->id,
            'catalog_product_id' => $this->coin->id, 'material' => 'gold', 'quantity' => 1, 'grams' => 1, 'rate' => 10000, 'credit_value' => 10000,
            'status' => SalesReturn::STATUS_PENDING]);
        \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\ListSalesReturns::class)
            ->assertCanSeeTableRecords([$return])
            ->assertTableColumnStateSet('branch_staff_phone', '9876543210', $return)
            ->assertTableColumnStateSet('branch_map_id', 'LJT01', $return)
            ->assertTableColumnStateSet('branch_incharge', 'Ravi', $return)
            ->assertTableColumnStateSet('branch_city', 'Salem', $return)
            ->searchTable('9876543210')->assertCanSeeTableRecords([$return])
            ->searchTable('LJT01')->assertCanSeeTableRecords([$return]);
        \Livewire\Livewire::test(\App\Filament\Resources\StockReturnResource\Pages\ListStockReturns::class)->assertOk();

        $payout = \App\Models\BranchPayoutRequest::forceCreate(['branch_id' => $this->branch->id, 'status' => 'requested', 'rows_count' => 1, 'amount' => 100]);
        \Livewire\Livewire::test(\App\Filament\Resources\BranchPayoutRequestResource\Pages\ListBranchPayoutRequests::class)
            ->assertTableColumnStateSet('branch.phone', '9876543210', $payout)
            ->searchTable('9876543210')->assertCanSeeTableRecords([$payout]);

        // the QR choice shows on the Sales Returns form
        $qr = $this->qr('QRF1', 11000);
        $this->plantQrCode($qr, 1);
        \Livewire\Livewire::test(\App\Filament\Resources\SalesReturnResource\Pages\CreateSalesReturn::class)
            ->fillForm(['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'bill_no' => 'QR:' . $qr->id])
            ->assertFormFieldIsVisible('qr_lines')->assertFormFieldIsHidden('collect_on')
            // the cart is fixed: rows the browser sends are ignored, the auto cart (1 coin) is billed
            ->fillForm(['qr_lines' => [['catalog_product_id' => $this->coin->id, 'quantity' => 5]], 'otp_code' => '123456'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame('redeemed', $qr->fresh()->status);
        $this->assertEquals(9155.0, $this->cashStock());
    }

    // ---- 2026-12-27 ----

    /** User 2026-12-27: the 40 % check is released; the dealer takes the stock back or the invoice amount in its branch Digi cash. */
    public function test_the_restock_lock_is_released_and_the_dealer_takes_the_stock_or_the_branch_digi_cash(): void
    {
        $this->branch->update(['order_limit' => 150000]);
        $login = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => 'LJT01']);
        $login->assignRole('distributor');
        Stock::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $this->coin->id, 'quantity' => 10]);
        $first = $this->redeem($this->qr('QRD1', 11845), 1);
        $second = $this->redeem($this->qr('QRD2', 11845), 1);
        $coins = fn () => (float) Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $this->coin->id)->sum('quantity');
        $orders = app(BranchOrderService::class);

        // the branch billed nothing — it raises its restock all the same
        $this->assertNull(BranchOrderService::restockHold($this->branch->id));
        $stock = $orders->createFromRedemption($first, $this->admin->id);
        $this->assertNull($stock->digi_credit);
        $orders->approve($stock->fresh(), $this->admin->id);
        $this->assertEquals([9.0, 0.0], [$coins(), (float) $this->branch->fresh()->digi_cash_balance]);

        // "I need the branch Digi wallet": the invoice amount, paid by Head Office on approval — no stock
        // (user 2026-12-27: "admin approval must need")
        $this->assertEquals((float) $second->grand_total, BranchOrderService::digiCreditFor($second));
        $digi = $orders->createFromRedemption($second, $login->id, true);
        $this->assertEquals([(float) $second->grand_total, 'pending', true], [(float) $digi->digi_credit, $digi->status, $digi->wantsDigiCash()]);
        $this->assertEquals(0.0, (float) $this->branch->fresh()->digi_cash_balance);   // nothing before the approval
        try {
            $orders->approve($digi->fresh(), $login->id);
            $this->fail('a dealer paid Digi cash');
        } catch (HttpException $e) {
            $this->assertSame('pending', $digi->fresh()->status);
        }
        $orders->approve($digi->fresh(), $this->admin->id);
        $this->assertEquals([9.0, (float) $second->grand_total, 'passed'],
            [$coins(), (float) $this->branch->fresh()->digi_cash_balance, $second->fresh()->payment_mode]);
        $this->assertSame(0, \App\Models\StockMovement::where('ref_type', 'branch_order')->where('ref_id', $digi->id)->count());
        try {
            $orders->createFromRedemption($second->fresh(), $this->admin->id);
            $this->fail('raised twice');
        } catch (HttpException $e) {
            $this->assertStringContainsString('already raised', $e->getMessage());
        }

        // Head Office takes it back: refused once the money is spent, unless it may go below zero
        $this->branch->update(['digi_cash_balance' => 100]);
        try {
            $orders->undoRestock($digi->fresh(), $this->admin, 'wrong choice');
            $this->fail('undone although spent');
        } catch (HttpException $e) {
            $this->assertStringContainsString('already spent', $e->getMessage());
        }
        $this->branch->update(['digi_cash_balance' => (float) $second->grand_total + 100]);
        $orders->undoRestock($digi->fresh(), $this->admin, 'wrong choice');
        $this->assertEquals([100.0, 'cancelled', 9.0], [(float) $this->branch->fresh()->digi_cash_balance, $digi->fresh()->status, $coins()]);

        // the popup on Redemption Invoices: the items, and the two choices
        $third = $this->redeem($this->qr('QRD3', 11845), 1);
        \Livewire\Livewire::test(\App\Filament\Resources\RedemptionInvoiceResource\Pages\ListRedemptionInvoices::class)
            ->filterTable('branch_id', $this->branch->id)   // Head Office opens the list on its own branch
            ->mountTableAction('restock', $third)->assertSee('I need the stock')->assertSee('I need the branch Digi wallet')
            ->setTableActionData(['want' => 'digi'])->callMountedTableAction()->assertHasNoTableActionErrors();
        $raised = \App\Models\BranchOrderRequest::where('redemption_invoice_id', $third->id)->firstOrFail();
        $this->assertEquals([(float) $third->grand_total, 'pending', 100.0], [(float) $raised->digi_credit, $raised->status, (float) $this->branch->fresh()->digi_cash_balance]);
        \Livewire\Livewire::test(\App\Filament\Resources\RedemptionInvoiceResource\Pages\ListRedemptionInvoices::class)->filterTable('branch_id', $this->branch->id)->assertSee('Pending — Digi cash');
        \Livewire\Livewire::test(\App\Filament\Resources\BranchOrderResource\Pages\ListBranchOrders::class)->assertSee('no stock');

        // Head Office holds no Digi cash
        $this->assertSame(0.0, BranchOrderService::digiCreditFor(new RedemptionInvoice(['branch_id' => 1, 'grand_total' => 5000])));
    }

    /** User 2026-12-27: on an order request the branch Digi cash buys materials only — never cash stock. */
    public function test_the_branch_digi_cash_orders_materials_only(): void
    {
        $this->branch->update(['digi_cash_balance' => 50000]);
        $orders = app(BranchOrderService::class);
        $order = fn (array $lines) => $orders->submit(['branch_id' => $this->branch->id, 'requested_by' => $this->admin->id, 'payment_type' => 'digi_cash', 'lines' => $lines]);
        foreach ([[['catalog_product_id' => $this->cash->id, 'weight' => 20000]],
            [['catalog_product_id' => $this->coin->id, 'weight' => 2], ['catalog_product_id' => $this->cash->id, 'weight' => 20000]]] as $lines) {
            try {
                $order($lines);
                $this->fail('cash stock ordered with Digi cash');
            } catch (HttpException $e) {
                $this->assertStringContainsString('cash stock cannot be ordered', $e->getMessage());
            }
        }
        $this->assertEquals(50000.0, (float) $this->branch->fresh()->digi_cash_balance);
        $made = $order([['catalog_product_id' => $this->coin->id, 'weight' => 2]]);   // 2 × 11,845
        $this->assertEquals([23690.0, 26310.0], [(float) $made->grand_total, (float) $this->branch->fresh()->digi_cash_balance]);
        // cash stock is still ordered against a bank payment
        $this->assertSame('pending', $orders->submit(['branch_id' => $this->branch->id, 'requested_by' => $this->admin->id, 'payment_type' => 'online',
            'lines' => [['catalog_product_id' => $this->cash->id, 'weight' => 20000]]])->status);
    }
}
