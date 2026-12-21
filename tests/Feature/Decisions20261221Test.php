<?php

namespace Tests\Feature;

use App\Models\Bond;
use App\Models\Branch;
use App\Models\CatalogProduct;
use App\Models\LiveRate;
use App\Models\Member;
use App\Models\MemberContract;
use App\Models\Plan;
use App\Models\Rank;
use App\Models\RdEntry;
use App\Models\RedeemableQr;
use App\Models\RedemptionInvoice;
use App\Models\RedemptionLine;
use App\Models\User;
use App\Services\BranchOrderService;
use App\Services\DealershipService;
use App\Services\Rd\GoldSavingSettlementService;
use App\Services\RdCollectionService;
use App\Services\Redeem\RedemptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * User 2026-12-21 (answers to the audit): URN compared without spaces / hyphens / leading zeros,
 * a customer's bill never changes the billing branch's level, Gold Saving settlement capped at
 * the scheme's dues with old-system coins counted and late dues until the settlement date,
 * redemption code 15 minutes / five attempts / locked until the next day, contract PDF only for
 * the branch that sold it.
 */
class Decisions20261221Test extends TestCase
{
    use RefreshDatabase;

    protected Branch $branch;

    protected Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'distributor']);
        Branch::create(['id' => 1, 'name' => 'HQ', 'country' => 'IN', 'level' => 'hq', 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Dealer Branch', 'country' => 'IN', 'level' => 'reseller', 'is_active' => true]);
        LiveRate::create(['country' => 'IN', 'gold' => 10000, 'silver' => 100, 'diamond' => 0, 'source' => 'manual', 'effective_at' => now()]);
        $rank = Rank::create(['code' => 'MEMBER', 'name' => ['en' => 'Member'], 'depth' => 0, 'is_active' => true]);
        $this->member = Member::forceCreate(['member_code' => 'LJC01', 'name' => 'Customer', 'phone' => '9000000001', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank->id]);
    }

    protected function refused(\Closure $try, string $needle): void
    {
        try {
            $try();
            $this->fail('accepted, expected: ' . $needle);
        } catch (HttpException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function test_urn_is_compared_without_spaces_hyphens_and_leading_zeros(): void
    {
        $this->assertSame('633564917808', BranchOrderService::urnKey('0633564917808'));
        $this->assertSame('633564917808', BranchOrderService::urnKey(' 6335-6491 7808 '));
        $this->assertSame('UTR44556677', BranchOrderService::urnKey('utr 4455-6677'));
        $this->assertNull(BranchOrderService::urnFormatProblem('UTR 4455-6677'));
        $this->assertNotNull(BranchOrderService::urnFormatProblem('LORD'));
        $this->assertNotNull(BranchOrderService::urnFormatProblem('6335/1'));

        $cash = CatalogProduct::create(['code' => 'CASHU', 'name' => ['en' => 'Cash stock'], 'material' => 'cash', 'gst_pct' => 0, 'is_active' => true]);
        $svc = app(BranchOrderService::class);
        $submit = fn (string $urn, float $amount = 100000) => $svc->submit([
            'branch_id' => $this->branch->id, 'requested_by' => null, 'payment_type' => 'online', 'urn_required' => true,
            'urn_no' => $urn, 'urn_amount' => 100000, 'lines' => [['catalog_product_id' => $cash->id, 'weight' => $amount]],
        ]);

        $first = $submit('633564917808');
        $this->assertSame('633564917808', $first->urn_key);
        // the same payment again with a zero in front, or split by a hyphen — nothing is left on it
        $this->refused(fn () => $submit('0633564917808'), 'only ₹0');
        $this->refused(fn () => $submit('6335-6491-7808'), 'only ₹0');
        $this->refused(fn () => $submit('SALES'), 'not a bank reference');
    }

    public function test_a_customers_dealership_bill_does_not_change_the_billing_branchs_level(): void
    {
        $taluka = Plan::create(['code' => 'P203X', 'hid' => 4, 'name' => ['en' => 'Taluka Dealership'], 'plan_type' => 2, 'type' => 'digital', 'min_value' => 500000, 'is_active' => true]);
        $svc = app(DealershipService::class);

        // the customer was only BILLED at the branch (members.branch_id) — no dealer login
        $this->assertNull($svc->applyPlanLevel($this->member, $taluka));
        $this->assertSame('reseller', $this->branch->fresh()->level);

        // the dealer who runs the branch is promoted by their own bill
        $dealer = Member::forceCreate(['member_code' => 'LJD01', 'name' => 'Dealer', 'phone' => '9000000002', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $this->member->rank_id]);
        User::forceCreate(['name' => 'Dealer', 'email' => 'ljd01@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => 'LJD01']);
        $this->assertSame('taluk', $svc->applyPlanLevel($dealer, $taluka));
    }

    protected function pendingQr(string $code): RedeemableQr
    {
        $plan = Plan::firstOrCreate(['code' => '500'], ['name' => ['en' => 'Plan 500'], 'plan_type' => 1, 'type' => 'digital', 'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $bond = Bond::create(['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id, 'bond_date' => now(),
            'value' => 5000, 'invoice_no' => 'INV-' . $code, 'status' => 'active']);

        return RedeemableQr::create(['bond_id' => $bond->id, 'member_id' => $this->member->id, 'branch_id' => $this->branch->id, 'invoice_no' => 'INV-' . $code,
            'qr_code' => $code, 'qr_mode' => 'cash', 'cash_worth' => 5000, 'status' => 'pending']);
    }

    public function test_the_redemption_code_expires_after_fifteen_minutes(): void
    {
        $qr = $this->pendingQr('QRX1');
        $svc = app(RedemptionService::class);
        $otp = $svc->generateOtp($qr);

        Carbon::setTestNow(now()->addMinutes(16));
        $this->refused(fn () => $svc->redeem(['qr_code' => 'QRX1', 'branch_id' => $this->branch->id, 'otp' => $otp, 'lines' => []]), 'expired');
        $this->assertSame(0, (int) $qr->fresh()->otp_attempts, 'an expired code is not a wrong attempt');
        Carbon::setTestNow();
    }

    public function test_five_wrong_codes_lock_the_qr_until_the_next_day(): void
    {
        $qr = $this->pendingQr('QRX2');
        $svc = app(RedemptionService::class);
        $otp = $svc->generateOtp($qr);
        $wrong = $otp === '11111' ? '22222' : '11111';
        $try = fn (string $code) => $svc->redeem(['qr_code' => 'QRX2', 'branch_id' => $this->branch->id, 'otp' => $code, 'lines' => []]);

        for ($i = 1; $i <= 4; $i++) {
            $this->refused(fn () => $try($wrong), (5 - $i) . ' attempt(s) left');
        }
        $this->refused(fn () => $try($wrong), 'cannot be redeemed until');
        $this->assertNotNull($qr->fresh()->otp_locked_until);

        // the right code no longer helps today, and no new code is issued
        $this->refused(fn () => $try($otp), 'Too many wrong OTP attempts');
        $this->refused(fn () => $svc->generateOtp($qr->fresh()), 'Too many wrong OTP attempts');

        Carbon::setTestNow(Carbon::tomorrow()->addHour());
        $this->assertNotEmpty($svc->generateOtp($qr->fresh()));
        Carbon::setTestNow();
    }

    protected function goldSaving(array $plan, array $bond = []): MemberContract
    {
        $plan = Plan::create($plan + ['code' => 'P200', 'name' => ['en' => 'Gold Saving'], 'plan_type' => 1, 'type' => 'rd',
            'min_value' => 1000, 'validity_months' => 11, 'settlement_bonus_months' => 1, 'is_contract' => true, 'is_active' => true]);
        $b = Bond::create($bond + ['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id, 'bond_date' => '2026-01-10',
            'value' => 1500, 'epin_value' => 1500, 'invoice_no' => 'INV-GS', 'status' => 'active']);

        return MemberContract::create(['contract_no' => 'C-GS', 'bond_id' => $b->id, 'member_id' => $this->member->id, 'plan_id' => $plan->id,
            'branch_id' => $this->branch->id, 'invoice_no' => $b->invoice_no, 'amount' => 1500, 'start_date' => '2026-01-10', 'end_date' => '2026-12-10',
            'content' => '', 'status' => 'active']);
    }

    public function test_gold_saving_settlement_never_counts_more_than_the_schemes_dues(): void
    {
        $contract = $this->goldSaving([]);
        foreach (range(1, 13) as $i) {   // 13 renewal rows on an 11-due scheme
            RdEntry::create(['bond_id' => $contract->bond_id, 'member_id' => $this->member->id, 'paid_on' => Carbon::parse('2026-01-10')->addMonths($i)->toDateString(),
                'value' => 1500, 'due_count' => $i + 1, 'branch_id' => $this->branch->id]);
        }

        $q = app(GoldSavingSettlementService::class)->quote($contract->fresh());
        $this->assertSame(11, $q['dues_paid']);
        $this->assertEquals(11 * 1500, $q['paid_total']);          // not 14 × 1,500
        $this->assertEquals(11 * 1500 + 1500, $q['worth']);        // + one bonus month
    }

    public function test_gold_saving_settlement_counts_coins_redeemed_in_the_old_system(): void
    {
        $contract = $this->goldSaving(['rd_qr_grams' => 0.1]);
        $line = fn (RedemptionInvoice $inv, float $qty) => RedemptionLine::forceCreate(['redemption_invoice_id' => $inv->id, 'description' => '100 mg Gold',
            'material' => 'gold', 'unit_weight' => 0.1, 'quantity' => $qty, 'rate' => 1500, 'amount' => 1500 * $qty, 'line_total' => 1500 * $qty]);
        $invoice = fn (string $no, string $qrCode) => RedemptionInvoice::forceCreate(['invoice_no' => $no, 'invoice_date' => '2026-05-10', 'bond_id' => $contract->bond_id,
            'member_id' => $this->member->id, 'branch_id' => $this->branch->id, 'legacy_restock' => 'approved', 'payment_reference' => $qrCode,
            'taxable_total' => 0, 'grand_total' => 0]);

        $line($invoice('601', 'AAA111'), 2);
        $line($invoice('602', 'AAA111'), 2);   // the same QR saved twice in the old system — counted once
        $line($invoice('603', 'BBB222'), 1);

        $q = app(GoldSavingSettlementService::class)->quote($contract->fresh());
        $this->assertSame(3, $q['coins_old_system']);
        $this->assertSame(3, $q['coins_redeemed']);
        $this->assertSame(3, $q['coins_given']);
    }

    public function test_late_gold_saving_dues_are_taken_until_the_settlement_date(): void
    {
        $contract = $this->goldSaving([]);                      // ends 10 Dec 2026, settled from 10 Jan 2027
        $bond = $contract->bond;
        $this->assertFalse(RdCollectionService::lateDueOpen($bond, Carbon::parse('2026-12-20')), 'an active bond needs no exception');

        $bond->update(['status' => 'closed']);                  // the nightly job closed it at its end date
        $this->assertTrue(RdCollectionService::lateDueOpen($bond->fresh(), Carbon::parse('2026-12-20')));
        $this->assertTrue(RdCollectionService::lateDueOpen($bond->fresh(), Carbon::parse('2027-01-10')));
        $this->assertFalse(RdCollectionService::lateDueOpen($bond->fresh(), Carbon::parse('2027-01-11')));

        $contract->update(['status' => 'force_closed']);
        $this->assertFalse(RdCollectionService::lateDueOpen($bond->fresh(), Carbon::parse('2026-12-20')));
    }

    public function test_a_dealer_opens_only_the_contracts_sold_at_its_branch(): void
    {
        $plan = Plan::create(['code' => '500', 'name' => ['en' => 'Plan 500'], 'plan_type' => 1, 'type' => 'digital', 'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $other = Branch::create(['name' => 'Other Branch', 'country' => 'IN', 'level' => 'reseller', 'is_active' => true]);
        $elsewhere = Bond::create(['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $other->id, 'bond_date' => now(),
            'value' => 5000, 'invoice_no' => 'INV-O1', 'status' => 'active']);

        $dealer = User::forceCreate(['name' => 'Dealer', 'email' => 'd@example.test', 'password' => bcrypt('x'), 'status' => 'active', 'branch_id' => $this->branch->id]);
        $dealer->assignRole('distributor');

        $this->actingAs($dealer)->get(route('contract.pdf', $elsewhere))->assertForbidden();
    }
}
