<?php

namespace Tests\Feature;

use App\Filament\Pages\Reports\BranchScorecard;
use App\Models\Branch;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Board 2026-12-02: Report → Branch Scorecard ranks the branches of a month. */
class BranchScorecardTest extends TestCase
{
    use RefreshDatabase;

    public function test_scorecard_ranks_branches_by_the_months_sales(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('email', 'admin@lordicl.com')->firstOrFail());
        $big = Branch::create(['name' => 'Big Branch', 'country' => 'IN', 'level' => 'taluka', 'is_active' => true]);
        $small = Branch::create(['name' => 'Small Branch', 'country' => 'IN', 'level' => 'taluka', 'is_active' => true]);
        $bill = fn (Branch $b, float $total, string $date, ?string $status = 'paid') => DB::table('sales_invoices')->insert([
            'invoice_no' => 'INV-' . uniqid(), 'date' => $date, 'customer_name' => 'X', 'branch_id' => $b->id, 'grand_total' => $total,
            'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $bill($big, 90000, now()->toDateString());
        $bill($big, 10000, now()->toDateString());
        $bill($big, 500000, now()->toDateString(), 'cancelled');           // a cancelled bill is not business
        $bill($small, 30000, now()->toDateString());
        $bill($small, 700000, now()->subMonths(2)->toDateString());         // another month

        $page = Livewire::test(BranchScorecard::class)->assertOk()
            ->assertCanSeeTableRecords([$big, $small], inOrder: true);
        $rows = $page->instance()->getTableRecords();
        $this->assertEquals(100000.0, (float) $rows->firstWhere('id', $big->id)->sales_value);
        $this->assertSame(2, (int) $rows->firstWhere('id', $big->id)->sales_bills);
        $this->assertEquals(30000.0, (float) $rows->firstWhere('id', $small->id)->sales_value);

        // two months back the order turns round
        $then = Livewire::test(BranchScorecard::class)->filterTable('month', ['month' => now()->subMonths(2)->format('Y-m')]);
        $this->assertEquals(700000.0, (float) $then->instance()->getTableRecords()->firstWhere('id', $small->id)->sales_value);
        $this->assertEquals(0.0, (float) $then->instance()->getTableRecords()->firstWhere('id', $big->id)->sales_value);
    }
}
