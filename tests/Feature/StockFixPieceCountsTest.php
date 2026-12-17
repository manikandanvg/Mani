<?php

namespace Tests\Feature;

use App\Models\Bond;
use App\Models\Branch;
use App\Models\BranchOrderLine;
use App\Models\BranchOrderRequest;
use App\Models\CatalogProduct;
use App\Models\ForceCloseStock;
use App\Models\Member;
use App\Models\Plan;
use App\Models\RedemptionInvoice;
use App\Models\RedemptionLine;
use App\Models\SaleLine;
use App\Models\SalesInvoice;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\BranchOrderService;
use App\Services\SalesCancelService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** User 2026-12-17: an old-system document counts PIECES — one 100 mg coin is never 10, one 2 g coin never half. */
class StockFixPieceCountsTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $branch;

    protected CatalogProduct $mg100;

    protected CatalogProduct $g2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->branch = Branch::create(['name' => 'Piece Branch', 'country' => 'IN', 'level' => 'district', 'is_active' => true]);
        $mk = fn (string $code, string $name, float $w) => CatalogProduct::create(['code' => $code, 'name' => ['en' => $name],
            'material' => 'gold', 'default_weight' => $w, 'gst_pct' => 3, 'is_active' => true]);
        $this->mg100 = $mk('PC100', '100 mg Gold', 0.1);
        $this->g2 = $mk('PC2', '2 g Gold', 2);
    }

    protected function bill(string $no, CatalogProduct $cp, float $qty): SalesInvoice
    {
        $invoice = SalesInvoice::create(['invoice_no' => $no, 'date' => '2026-08-27', 'customer_name' => 'Old Cust',
            'branch_id' => $this->branch->id, 'net_total' => 2000, 'grand_total' => 2060, 'payment_type' => 'cash']);
        SaleLine::create(['invoice_id' => $invoice->id, 'catalog_product_id' => $cp->id, 'material' => 'gold',
            'description' => 'coin', 'qty' => $qty, 'rate' => 14000, 'line_total' => 2000]);

        return $invoice->fresh('lines');
    }

    protected function redemption(string $no, CatalogProduct $cp, float $pieces, float $unit, ?int $bondId = null): RedemptionInvoice
    {
        $invoice = RedemptionInvoice::create(['invoice_no' => $no, 'invoice_date' => '2026-10-21', 'branch_id' => $this->branch->id,
            'bond_id' => $bondId, 'grand_total' => 1000]);
        RedemptionLine::create(['redemption_invoice_id' => $invoice->id, 'catalog_product_id' => $cp->id, 'description' => 'coin',
            'hsn_code' => '71082000', 'material' => 'gold', 'unit_weight' => $unit, 'quantity' => $pieces, 'rate' => 1000,
            'gst_pct' => 3, 'amount' => 1000, 'line_total' => 1000]);

        return $invoice->fresh('lines');
    }

    protected function order(string $no, RedemptionInvoice $invoice, string $status, array $lines): BranchOrderRequest
    {
        $order = BranchOrderRequest::create(['request_no' => $no, 'source' => BranchOrderService::SOURCE_REDEMPTION,
            'source_ref' => $invoice->id, 'redemption_invoice_id' => $invoice->id, 'branch_id' => $this->branch->id,
            'no_of_items' => count($lines), 'cross_total' => 1, 'gst_total' => 1, 'grand_total' => 2, 'payment_type' => 'cash', 'status' => $status]);
        foreach ($lines as [$cp, $weight]) {
            BranchOrderLine::create(['order_request_id' => $order->id, 'catalog_product_id' => $cp->id, 'material' => 'gold',
                'description' => 'coin', 'weight' => $weight, 'rate' => 10000, 'making_charge_pct' => 2.5, 'wastage_charge_pct' => 2.5,
                'hallmark_charge' => 0, 'gst_pct' => 3, 'line_total' => 1]);
        }

        return $order;
    }

    protected function move(string $ref, int $refId, CatalogProduct $cp, float $qty): StockMovement
    {
        $stock = Stock::firstOrCreate(['branch_id' => $this->branch->id, 'catalog_product_id' => $cp->id, 'order_line_id' => 0], ['quantity' => 0]);
        $stock->increment('quantity', $qty);

        return StockMovement::create(['branch_id' => $this->branch->id, 'catalog_product_id' => $cp->id, 'type' => 'adjustment',
            'qty_change' => $qty, 'balance_after' => $stock->fresh()->quantity, 'ref_type' => $ref, 'ref_id' => $refId, 'moved_on' => '2026-11-23']);
    }

    protected function qty(CatalogProduct $cp): float
    {
        return (float) Stock::where('branch_id', $this->branch->id)->where('catalog_product_id', $cp->id)->value('quantity');
    }

    public function test_an_old_bill_counts_pieces_and_a_new_bill_grams(): void
    {
        $service = app(SalesCancelService::class);
        $this->assertEquals([$this->mg100->id => 1.0], $service->soldPieces($this->bill('23178', $this->mg100, 1)));
        $this->assertEquals([$this->g2->id => 3.0], $service->soldPieces($this->bill('23179', $this->g2, 3)));
        $this->assertEquals([$this->mg100->id => 10.0], $service->soldPieces($this->bill('INV-T-0001', $this->mg100, 1)));
    }

    public function test_a_restock_of_a_cart_copied_from_a_bill_orders_the_right_weight(): void
    {
        $plan = Plan::create(['code' => 'PCP', 'name' => ['en' => 'Piece plan'], 'plan_type' => 2, 'type' => 'gold',
            'min_value' => 0, 'validity_months' => 11, 'is_active' => true]);
        $bond = fn (string $no) => Bond::create(['member_id' => Member::firstOrFail()->id, 'plan_id' => $plan->id,
            'branch_id' => $this->branch->id, 'bond_date' => '2026-08-27', 'value' => 1000, 'invoice_no' => $no, 'status' => 'active'])->id;
        $weight = fn (RedemptionInvoice $i) => app(BranchOrderService::class)->previewFromRedemption($i)['lines'][0]['weight'];

        $this->assertEquals(4.0, $weight($this->redemption('RDM-T-1', $this->g2, 2, 0, $bond('21048'))));       // 2 coins
        $this->assertEquals(2.0, $weight($this->redemption('RDM-T-2', $this->g2, 2, 0, $bond('INV-T-0002'))));  // 2 g
        $this->assertEquals(2.0, $weight($this->redemption('RDM-T-3', $this->g2, 1, 2)));                         // 1 × 2 g
    }

    public function test_the_command_reports_then_corrects_once(): void
    {
        $old = $this->bill('23178', $this->mg100, 1);
        $put = $this->move('sale_cancel', $old->id, $this->mg100, 10);
        $register = ForceCloseStock::record('bill_stock', null, $this->branch->id, $this->mg100->id, 10, '23178', null, $put->id, null);
        $new = $this->bill('INV-T-0003', $this->mg100, 1);
        $this->move('sale_cancel', $new->id, $this->mg100, 10);                          // 1 g = 10 coins: right

        $approved = $this->order('ORD-T1', $this->redemption('4403', $this->g2, 1, 2), 'approved', [[$this->g2, 1]]);
        $this->move('branch_order', $approved->id, $this->g2, 0.5);
        $pending = $this->order('ORD-T2', $this->redemption('4211', $this->g2, 1, 2), 'pending', [[$this->g2, 1]]);
        $odd = $this->order('ORD-T3', $this->redemption('4212', $this->g2, 1, 2), 'pending', [[$this->mg100, 1]]);

        $this->artisan('stock:fix-piece-counts')->expectsOutputToContain('Report only')->assertSuccessful();
        $this->assertEquals(20, $this->qty($this->mg100));
        $this->assertEquals(0.5, $this->qty($this->g2));
        $this->assertEquals(1, (float) $pending->lines()->first()->weight);

        $this->artisan('stock:fix-piece-counts', ['--apply' => true])->expectsOutputToContain('ORD-T3')->assertSuccessful();
        $this->assertEquals(11, $this->qty($this->mg100));
        $this->assertEquals(1, $this->qty($this->g2));
        $this->assertEquals(1, (float) $register->fresh()->quantity);
        $this->assertEquals(11, (float) StockMovement::where('catalog_product_id', $this->mg100->id)->latest('id')->value('balance_after'));
        $this->assertEquals(2, (float) $pending->lines()->first()->weight);
        $this->assertEquals(21630, (float) $pending->fresh()->grand_total);              // 2 g × 10,000 + 5 % + 3 % GST
        $this->assertEquals(1, (float) $odd->lines()->first()->weight);                  // other item: by hand

        // Track Stock names the correction and its reason
        $this->actingAs(\App\Models\User::whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->firstOrFail());
        $page = \Livewire\Livewire::test(\App\Filament\Pages\Track\TrackStock::class)
            ->fillForm(['branch_id' => $this->branch->id])->call('lookup');
        $rows = collect($page->get('sections'))->last()['rows'];
        $row = collect($rows)->first(fn ($r) => $r[3] === 'Correction' && str_contains($r[4], '23178'));
        $this->assertSame('Bill 23178 is due 1 piece(s), 10 were entered', $row[4]);
        $this->assertTrue(collect($rows)->contains(fn ($r) => $r[3] === 'Sales bill cancelled' && str_contains($r[4], 'Old Cust')));

        $count = StockMovement::count();
        $this->artisan('stock:fix-piece-counts', ['--apply' => true])->assertSuccessful();
        $this->assertSame($count, StockMovement::count());
    }

    public function test_an_item_head_office_adjusted_by_hand_afterwards_is_left_alone(): void
    {
        $order = $this->order('ORD-T4', $this->redemption('4402', $this->mg100, 1, 0.1), 'approved', [[$this->mg100, 1]]);
        $this->move('branch_order', $order->id, $this->mg100, 10);
        $this->move('hq_adjustment', 0, $this->mg100, -9);

        $this->artisan('stock:fix-piece-counts', ['--apply' => true])->expectsOutputToContain('already adjusted')->assertSuccessful();
        $this->assertEquals(1, $this->qty($this->mg100));
    }
}
