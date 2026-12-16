<?php

namespace Tests\Feature;

use App\Filament\Resources\BondResource\Pages\ListBonds;
use App\Filament\Resources\SalesInvoiceResource\Pages\ListSalesInvoices;
use App\Filament\Resources\SupportTicketResource\Pages\CreateSupportTicket;
use App\Models\AdvanceBooking;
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
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\Stock;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\AdvanceBookingService;
use App\Services\Contract\ContractContentBuilder;
use App\Services\ContractSettlementService;
use App\Services\Rd\GoldSavingSettlementService;
use App\Services\Redeem\RedemptionService;
use App\Services\SalesReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Board 2026-12-09 (file 09-12-2026.txt): a QR waiting on Sales Returns is not redeemed, the
 * advance booking with booker / several items / free value / documents, User ID + phone on
 * Contracts, pay-mode filter and wide search under Sales & Contracts, Gold Saving settled one
 * month after its end date, the settlement ticket check and the Gold Saving contract chart.
 */
class Board20261209Test extends TestCase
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
        Role::firstOrCreate(['name' => 'distributor']);
        Branch::create(['id' => 1, 'name' => 'HQ', 'country' => 'IN', 'level' => 'hq', 'is_active' => true]);
        $this->branch = Branch::create(['name' => 'Taluka Branch', 'city' => 'Salem', 'country' => 'IN', 'level' => 'taluk', 'is_active' => true]);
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
    }

    protected function contract(Plan $plan, string $start, string $end, string $no, array $bond = []): MemberContract
    {
        $b = Bond::create(array_merge(['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id, 'bond_date' => $start,
            'value' => 1000, 'epin_value' => 1000, 'invoice_no' => 'INV-' . $no, 'status' => 'active'], $bond));

        return MemberContract::create(['contract_no' => $no, 'bond_id' => $b->id, 'member_id' => $this->member->id, 'plan_id' => $plan->id,
            'branch_id' => $this->branch->id, 'invoice_no' => $b->invoice_no, 'amount' => 1000, 'start_date' => $start, 'end_date' => $end,
            'content' => '', 'status' => 'active']);
    }

    protected function goldSaving(): Plan
    {
        return Plan::create(['code' => 'P200', 'name' => ['en' => 'G11 Gold Savings Plan PLUS3'], 'plan_type' => 1, 'type' => 'rd',
            'min_value' => 1000, 'validity_months' => 11, 'settlement_bonus_months' => 3, 'is_contract' => true, 'is_active' => true]);
    }

    // ---- item 1 ----

    public function test_a_qr_awaiting_head_office_approval_is_not_redeemed(): void
    {
        $plan = Plan::create(['code' => '500', 'name' => ['en' => 'Plan 500'], 'plan_type' => 1, 'type' => 'digital', 'min_value' => 0, 'allocation_bv' => 100, 'is_active' => true]);
        $bond = Bond::create(['member_id' => $this->member->id, 'plan_id' => $plan->id, 'branch_id' => $this->branch->id, 'bond_date' => now(),
            'value' => 11000, 'invoice_no' => 'INV-Q1', 'status' => 'active']);
        $qr = RedeemableQr::create(['bond_id' => $bond->id, 'member_id' => $this->member->id, 'branch_id' => $this->branch->id,
            'invoice_no' => 'INV-Q1', 'qr_code' => 'QRW1', 'qr_mode' => 'cash', 'kind' => 'billing', 'cash_worth' => 11000, 'status' => 'pending']);
        $dealer = User::forceCreate(['name' => 'Dealer', 'email' => 'dealer@example.test', 'password' => bcrypt('x'), 'status' => 'active',
            'branch_id' => $this->branch->id, 'member_code' => 'LJT01']);
        $dealer->assignRole('distributor');
        Cache::put('sales-return-code:' . $this->branch->id . ':' . $this->member->id, [
            'hash' => Hash::make('123456'), 'for' => 'QR:' . $qr->id . '|' . $this->coin->id . 'x1', 'attempts' => 0,
        ], now()->addMinutes(10));

        $returns = app(SalesReturnService::class);
        $return = $returns->createFromQr(['branch_id' => $this->branch->id, 'member_id' => $this->member->id, 'qr_id' => $qr->id,
            'otp_code' => '123456', 'created_by' => $dealer->id]);
        $this->assertSame(SalesReturn::STATUS_QR_APPROVAL, $return->status);

        $redeem = app(RedemptionService::class);
        foreach ([$this->branch->id, 1] as $branchId) {   // not at the branch, not at Head Office
            try {
                $redeem->lookup('QRW1', $branchId);
                $this->fail('a QR awaiting approval was accepted on Redeem QR');
            } catch (HttpException $e) {
                $this->assertStringContainsString('awaiting Head Office approval', $e->getMessage());
            }
        }
        $redeem->generateOtp($qr);
        try {
            $redeem->redeem(['qr_code' => 'QRW1', 'branch_id' => $this->branch->id, 'otp' => $qr->fresh()->otp,
                'lines' => [['catalog_product_id' => $this->coin->id, 'unit_weight' => 1, 'quantity' => 1]]]);
            $this->fail('a QR awaiting approval was redeemed');
        } catch (HttpException $e) {
            $this->assertStringContainsString($return->return_no, $e->getMessage());
        }
        $this->assertSame('pending', $qr->fresh()->status);
        $this->assertArrayNotHasKey('QR:' . $qr->id, $returns->pendingQrOptions($this->member->id, $this->branch->id));

        // rejected by Head Office → it is redeemable again
        $returns->rejectQr($return, $this->admin->id, 'not agreed');
        $this->assertSame('B', $redeem->lookup('QRW1', $this->branch->id)['mode']);
    }

    // ---- item 2 ----

    public function test_an_advance_booking_takes_a_free_value_a_booker_several_items_and_documents(): void
    {
        $svc = app(AdvanceBookingService::class);
        $plan = Plan::create(['code' => 'P203', 'name' => ['en' => 'Taluka Dealership'], 'type' => 'digital', 'min_value' => 50000, 'is_active' => true]);
        $silver = CatalogProduct::create(['code' => 'S2', 'name' => ['en' => '2 g Silver'], 'material' => 'silver', 'default_weight' => 2,
            'gm_margin' => 0, 'making_charge_pct' => 0, 'wastage_charge_pct' => 0, 'hallmark_charge' => 0, 'gst_pct' => 0, 'is_active' => true]);
        $base = ['branch_id' => $this->branch->id, 'kind' => 'cash', 'plan_id' => $plan->id, 'booker_name' => 'Kumar', 'booker_phone' => '98400 12345'];

        try {   // below the scheme minimum
            $svc->create($base + ['target_amount' => 49999, 'amount' => 5000, 'urn_no' => 'UTR 1']);
            $this->fail('booked below the minimum');
        } catch (HttpException $e) {
            $this->assertStringContainsString('at least the scheme minimum', $e->getMessage());
        }
        // any value above the minimum — not a multiple of it
        $booking = $svc->create($base + ['target_amount' => 62500, 'amount' => 6250, 'urn_no' => 'UTR 3',
            'items' => [['catalog_product_id' => $this->coin->id, 'quantity' => 3], ['catalog_product_id' => $silver->id, 'quantity' => 5]],
            'documents' => ['advance-booking-documents/form.pdf', 'advance-booking-documents/aadhaar.jpg']]);
        $this->assertSame('Kumar', $booking->booker_name);
        $this->assertSame('9840012345', $booking->booker_phone);
        $this->assertNull($booking->purpose);
        $this->assertSame(['3 × 1 g Gold', '5 × 2 g Silver'], $booking->itemLines());
        $this->assertCount(2, $booking->documents);
        $this->assertEquals(56250.0, $booking->balance());

        // "expected to purchase" is a dummy cart: far above the value booked, it is still only recorded …
        $big = $svc->create($base + ['target_amount' => 50000, 'amount' => 5000, 'urn_no' => 'UTR 2',
            'items' => [['catalog_product_id' => $this->coin->id, 'quantity' => 40]]]);
        $this->assertSame(['40 × 1 g Gold'], $big->itemLines());

        // … and the approval gives the whole fund as cash stock, no coins
        $svc->topUp($booking, 56250, 'UTR 4');
        $approved = $svc->approve($booking->fresh(), $this->admin);
        $stock = fn (CatalogProduct $cp) => (float) Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $cp->id)->value('quantity');
        $this->assertSame(AdvanceBooking::STATUS_APPROVED, $approved->status);
        $this->assertEquals(62500.0, $stock($this->cash));
        $this->assertEquals(0.0, $stock($this->coin));
        $this->assertSame(['3 × 1 g Gold', '5 × 2 g Silver'], $approved->itemLines());

        // the form asks for the booker, not for a purpose
        Livewire::test(\App\Filament\Resources\AdvanceBookingResource\Pages\ManageAdvanceBookings::class)
            ->callAction('book', data: ['branch_id' => $this->branch->id, 'plan_id' => $plan->id, 'target_amount' => 40000, 'amount' => 1, 'urn_no' => 'UTR 9'])
            ->assertHasActionErrors(['target_amount', 'booker_name' => 'required', 'booker_phone' => 'required', 'attachment' => 'required']);
        $this->assertSame(2, AdvanceBooking::count());
    }

    // ---- items 3, 4, 5 ----

    public function test_contracts_show_user_id_and_phone_and_the_search_finds_any_detail(): void
    {
        $plan = Plan::create(['code' => 'P202', 'name' => ['en' => 'G12 Forward contractors'], 'plan_type' => 2, 'type' => 'digital', 'min_value' => 0, 'is_active' => true]);
        $mine = $this->contract($plan, '2026-02-05', '2027-02-05', 'LJC-000777', ['value' => 48000])->bond;
        $other = Member::forceCreate(['member_code' => 'LJT02', 'name' => 'Someone Else', 'phone' => '9111111111', 'branch_id' => $this->branch->id,
            'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $this->member->rank_id]);
        $g5 = Plan::create(['code' => 'P201', 'name' => ['en' => 'G5 Retailer Plan'], 'plan_type' => 2, 'type' => 'digital', 'min_value' => 0, 'is_active' => true]);
        $theirs = Bond::create(['member_id' => $other->id, 'plan_id' => $g5->id, 'branch_id' => 1, 'bond_date' => '2026-03-01',
            'value' => 1000, 'invoice_no' => 'INV-OTHER', 'status' => 'active']);

        $page = Livewire::test(ListBonds::class)
            ->assertTableColumnExists('member.member_code')
            ->assertTableColumnExists('member.phone');
        foreach (['LJT01', '9000000001', 'Forward', 'P202', 'Salem', 'LJC-000777', '48000', 'INV-LJC'] as $word) {
            $page->searchTable($word)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);
        }
        $page->searchTable('LJT02 Else')->assertCanSeeTableRecords([$theirs])->assertCanNotSeeTableRecords([$mine]);
    }

    public function test_manage_sales_filters_cash_from_wallet_bills(): void
    {
        $bill = fn (string $no, string $type) => SalesInvoice::create(['invoice_no' => $no, 'date' => now()->toDateString(), 'customer_member_id' => $this->member->id,
            'customer_name' => 'Buyer', 'branch_id' => $this->branch->id, 'grand_total' => 1000, 'net_total' => 1000, 'received' => 1000,
            'payment_type' => $type, 'remarks' => 'SALES']);
        $cash = $bill('B-CASH', 'cash');
        $wallet = $bill('B-WALLET', \App\Services\SalesService::PAY_WALLET);

        // the list opens on Head Office's bills — pick the branch, then the pay mode
        $list = fn () => Livewire::test(ListSalesInvoices::class)->filterTable('branch_id', $this->branch->id);
        $list()->assertCanSeeTableRecords([$cash, $wallet])
            ->filterTable('payment_type', [\App\Services\SalesService::PAY_WALLET])
            ->assertCanSeeTableRecords([$wallet])->assertCanNotSeeTableRecords([$cash]);
        $list()->filterTable('payment_type', ['cash'])
            ->assertCanSeeTableRecords([$cash])->assertCanNotSeeTableRecords([$wallet]);
        $list()->searchTable('9000000001')->assertCanSeeTableRecords([$cash, $wallet])
            ->searchTable('B-WALLET')->assertCanSeeTableRecords([$wallet])->assertCanNotSeeTableRecords([$cash]);
    }

    // ---- item 6 ----

    public function test_gold_saving_is_settled_one_month_after_its_end_date_and_other_schemes_on_it(): void
    {
        $g11 = $this->contract($this->goldSaving(), '2026-01-10', '2026-12-10', 'LJC-G11');
        $g12 = $this->contract(Plan::create(['code' => 'P202', 'name' => ['en' => 'G12 Forward contractors'], 'plan_type' => 2, 'type' => 'digital',
            'min_value' => 0, 'validity_months' => 12, 'settlement_cycle_months' => 12, 'settlement_qr_pct' => 100, 'settlement_alloc_pct' => 100,
            'is_active' => true]), '2026-01-10', '2027-01-10', 'LJC-G12');

        $this->assertSame('2027-01-10', $g11->settlementDate()->toDateString());
        $this->assertSame(['2027-01-10'], array_map(fn ($d) => $d->toDateString(), ContractSettlementService::milestones($g11)));
        $this->assertSame('2027-01-10', $g12->settlementDate()->toDateString());   // the end date itself

        // ended, but the month has not passed
        $this->assertFalse(GoldSavingSettlementService::canSettle($g11, Carbon::parse('2026-12-20')));
        $this->assertFalse(GoldSavingSettlementService::canSettle($g11, Carbon::parse('2027-01-09')));
        $this->assertTrue(GoldSavingSettlementService::canSettle($g11, Carbon::parse('2027-01-10')));
    }

    // ---- item 7 ----

    public function test_a_settlement_ticket_is_raised_only_when_head_office_can_settle(): void
    {
        $g11 = $this->contract($this->goldSaving(), '2026-01-10', '2026-12-10', 'LJC-G11');

        $why = ContractSettlementService::ticketBlock($this->member, Carbon::parse('2026-12-20'));
        $this->assertStringContainsString('10 Jan 2027', (string) $why);
        $this->assertStringContainsString('LJC-G11', (string) $why);
        $this->assertNull(ContractSettlementService::ticketBlock($this->member, Carbon::parse('2027-01-10')));

        // a distributor of ANOTHER branch (or an expired one) is offered to a dealer login
        $far = Member::forceCreate(['member_code' => 'LJT09', 'name' => 'Far Away', 'phone' => '9222222222', 'branch_id' => 1,
            'joined_on' => '2024-01-01', 'placement' => 'level', 'status' => 'inactive', 'rank_id' => $this->member->rank_id]);
        $this->assertStringContainsString('has no contract', (string) ContractSettlementService::ticketBlock($far));

        $form = ['subject' => 'Settle my contract', 'category' => 'settlement', 'priority' => 'medium', 'member_id' => $this->member->id,
            'attachments' => ['ticket-attachments/x.jpg']];
        Carbon::setTestNow('2026-12-20 10:00:00');
        Livewire::test(CreateSupportTicket::class)->fillForm($form)->call('create')->assertNotified('Settlement ticket not raised');
        $this->assertSame(0, SupportTicket::count());
        // any other category is not checked
        Livewire::test(CreateSupportTicket::class)->fillForm(['category' => 'general'] + $form)->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, SupportTicket::count());

        Carbon::setTestNow('2027-01-10 10:00:00');
        Livewire::test(CreateSupportTicket::class)->fillForm($form)->call('create')->assertHasNoFormErrors();
        $this->assertSame(2, SupportTicket::count());
        Carbon::setTestNow();
        $this->assertNotNull($g11);
    }

    // ---- item 8: board decision — the old amount was carried into the new contract ----

    public function test_an_ended_g12_contract_is_carried_over_into_its_follow_on_and_not_settled_twice(): void
    {
        $g12 = Plan::create(['code' => 'P202', 'name' => ['en' => 'G12 Forward contractors'], 'plan_type' => 2, 'type' => 'digital',
            'min_value' => 0, 'validity_months' => 12, 'settlement_cycle_months' => 12, 'settlement_qr_pct' => 100, 'settlement_alloc_pct' => 100,
            'is_active' => true]);
        $old = $this->contract($g12, '2024-02-05', '2025-02-05', 'LEG-OLD');
        $old->update(['status' => 'closed', 'source' => MemberContract::SOURCE_LEGACY]);
        $new = $this->contract($g12, '2025-02-20', '2026-02-20', 'LEG-NEW');
        $alone = $this->contract($g12, '2024-03-01', '2025-03-01', 'LEG-ALONE');   // taken before LEG-OLD ended? no — a later one exists (LEG-NEW)
        $svc = app(ContractSettlementService::class);

        $this->assertTrue(ContractSettlementService::canGenerate($old));
        $this->assertTrue(ContractSettlementService::canCarryOver($old));
        $this->assertFalse(ContractSettlementService::canCarryOver($this->contract($g12, '2026-06-01', '2027-06-01', 'LEG-RUN')));   // still running

        // dry run writes nothing; the window picks LEG-NEW for LEG-OLD, LEG-ALONE (ended 01-03-2025) is paired with it too
        $this->artisan('contracts:carry-over')->assertSuccessful();
        $this->assertNull($old->fresh()->carried_into_id);

        $done = $svc->carryOver($old, $new->id, 'board 09-12-2026', $this->admin->id);
        $this->assertSame($new->id, (int) $done->carried_into_id);
        $this->assertSame('closed', $done->status);
        $this->assertFalse(ContractSettlementService::canGenerate($done->fresh()));          // never settled on its own
        $this->assertFalse(ContractSettlementService::settleableNow($done->fresh()));
        $this->assertTrue(ContractSettlementService::canGenerate($new->fresh()));            // the new one is, in full
        $this->assertSame(0, \App\Models\ContractSettlement::count());
        try {
            $svc->generateQr($done->fresh(), 1000, null, $this->admin->id);
            $this->fail('a carried-over contract was settled');
        } catch (HttpException) {
        }

        Livewire::test(\App\Filament\Resources\MemberContractResource\Pages\ListMemberContracts::class)
            ->assertTableActionHidden('carry_over', $done)
            ->assertTableActionHidden('settle_gold_qr', $done)
            ->assertTableActionVisible('carry_over', $alone)
            ->filterTable('stage', 'carried')
            ->assertCanSeeTableRecords([$done])->assertCanNotSeeTableRecords([$new]);

        $svc->undoCarryOver($done->fresh());
        $this->assertTrue(ContractSettlementService::canGenerate($old->fresh()));
        $this->assertSame('closed', $old->fresh()->status);
    }

    // ---- item 9 ----

    public function test_the_gold_saving_contract_lays_the_months_across_the_page(): void
    {
        $contract = $this->contract($this->goldSaving(), '2026-01-10', '2026-12-10', 'LJC-G11');
        RdEntry::create(['bond_id' => $contract->bond_id, 'member_id' => $this->member->id, 'paid_on' => '2026-02-12', 'value' => 1000,
            'due_count' => 2, 'branch_id' => $this->branch->id]);

        $body = app(ContractContentBuilder::class)->build($contract->bond->load('plan'));

        $this->assertSame(5, substr_count($body, '<tr>'), 'savings rows (2) + the chart: months, dates, amounts');
        $this->assertStringContainsString('10/01/2026', $body);      // month 1 — the joining date
        $this->assertStringContainsString('12/02/2026', $body);      // month 2 — the day it was paid
        $this->assertStringContainsString('10/11/2026', $body);      // month 11 — still to come
        $this->assertStringNotContainsString('Settlement will be scheduled', $body);

        // User 2026-12-17: the printed end date carries the month until the settlement; the stored one does not
        $print = fn ($bond) => preg_replace('/\s+/', ' ', strip_tags(view('pdf.contract', ['bond' => $bond])->render()));
        $this->assertStringContainsString('CONTRACT END DATE:10-01-2027', $print($contract->bond));
        $this->assertSame('2026-12-10', $contract->fresh()->end_date->toDateString());
        $this->assertSame('2027-01-10', ContractSettlementService::settlementDate($contract->fresh())->toDateString());
        $other = Plan::create(['code' => 'P290', 'name' => ['en' => 'Other'], 'plan_type' => 1, 'type' => 'gold', 'min_value' => 1000, 'allocation_bv' => 0, 'validity_months' => 11, 'is_contract' => true, 'is_active' => true]);
        $this->assertStringContainsString('CONTRACT END DATE:10-12-2026', $print($this->contract($other, '2026-01-10', '2026-12-10', 'LJC-OTH')->bond->load('plan')));
    }
}
