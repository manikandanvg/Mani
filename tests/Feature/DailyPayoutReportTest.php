<?php

namespace Tests\Feature;

use App\Filament\Resources\DailyPayoutRunResource;
use App\Filament\Resources\DailyPayoutRunResource\Pages\ListDailyPayoutRuns;
use App\Filament\Resources\DailyPayoutRunResource\Pages\ViewDailyPayoutRun;
use App\Models\Branch;
use App\Models\CommissionLedger;
use App\Models\DailyPayoutRun;
use App\Models\Member;
use App\Models\Rank;
use App\Models\ResellerCommission;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * User 2027-01-02: the nightly `commission:daily-payout` keeps a record — a run row with the
 * totals per income, the entries it settled, and a log file listing every entry per
 * beneficiary (Commissions → Daily Payouts).
 */
class DailyPayoutReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_run_records_its_totals_entries_and_log(): void
    {
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        Carbon::setTestNow('2027-01-03 01:00:00');

        $m = Member::create(['member_code' => 'LJW27DP1', 'name' => 'Daily One', 'phone' => '9000000001', 'joined_on' => now(), 'placement' => 'level', 'rank_id' => Rank::where('depth', 0)->value('id'), 'status' => 'active']);
        $ic = fn (string $day, float $amount) => CommissionLedger::create(['type' => 'IC', 'member_id' => $m->id, 'amount' => $amount, 'status' => 'pending', 'earned_on' => $day, 'invoice_no' => 'INV-1', 'level' => 1]);
        $a = $ic('2027-01-01', 250);
        $b = $ic('2027-01-02', 150);
        $today = $ic('2027-01-03', 999);          // today's — tomorrow night's
        $old = $ic('2026-12-30', 500);            // before the new rule — the admin's

        $dealer = Branch::where('name', 'Trichy — Aishwaryam Jewellers')->firstOrFail();
        $orphan = Branch::create(['name' => 'No Login Branch', 'country' => 'IN', 'level' => 'reseller', 'is_active' => true]);
        $margin = fn (Branch $br, int $type, float $v) => ResellerCommission::create(['bill_date' => '2027-01-02', 'com_type_id' => $type, 'branch_id' => $br->id, 'com_value' => $v, 'status' => 'passed', 'invoice_no' => 'INV-2']);
        $bill = $margin($dealer, ResellerCommission::COM_BILL_MARGIN, 1200);
        $gold = $margin($orphan, ResellerCommission::COM_GOLD_MARGIN, 100);
        $transfer = $margin($dealer, ResellerCommission::COM_STOCK_TRANSFER_MARGIN, 300);   // not a daily income

        $this->artisan('commission:daily-payout')->assertSuccessful();

        $run = DailyPayoutRun::sole();
        $this->assertSame('done', $run->status);
        $this->assertSame('2027-01-02', $run->settled_upto->toDateString());
        $this->assertSame(4, $run->entries);
        $this->assertEquals(1700.0, (float) $run->gross);
        $this->assertEquals(85.0, (float) $run->tds);
        $this->assertEquals(85.0, (float) $run->service_charge);
        $this->assertEquals(1530.0, (float) $run->net);
        $this->assertEquals(90.0, (float) $run->no_wallet, 'the margin of a branch with no distributor member is marked paid, no wallet credited');
        $this->assertSame(2, $run->streams['IC']['rows']);
        $this->assertSame(1, $run->streams['IC']['beneficiaries']);
        $this->assertEquals(360.0, $run->streams['IC']['net']);
        $this->assertEquals(1080.0, $run->streams['BILL_MARGIN']['net']);
        $this->assertSame(0, $run->streams['SILVER_MARGIN']['rows']);

        // the settled entries carry the run; the others are untouched
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $run->ledgerRows()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$bill->id, $gold->id], $run->marginRows()->pluck('id')->all());
        foreach ([$today, $old, $transfer] as $row) {
            $this->assertNotSame('paid', $row->fresh()->status);
            $this->assertNull($row->fresh()->daily_payout_run_id);
        }
        $this->assertEquals(360.0, (float) $m->fresh()->wallet->cash_balance);

        // the log names every entry under its beneficiary
        Storage::disk('local')->assertExists($run->log_path);
        $log = Storage::disk('local')->get($run->log_path);
        $this->assertStringContainsString('LJW27DP1  Daily One', $log);
        $this->assertStringContainsString("#{$a->id}  2027-01-01  bill INV-1", $log);
        $this->assertStringContainsString('gross 250.00  TDS 12.50  SC 12.50  net 225.00', $log);
        $this->assertStringContainsString('NO distributor member', $log);
        $this->assertStringContainsString('RUN TOTAL : 4 entries, gross 1700.00  TDS 85.00  SC 85.00  net 1530.00', $log);

        // next night: nothing of these is paid again — a second run records only the new day
        Carbon::setTestNow('2027-01-04 01:00:00');
        $this->artisan('commission:daily-payout')->assertSuccessful();
        $second = DailyPayoutRun::orderByDesc('id')->first();
        $this->assertSame(1, $second->entries);
        $this->assertEquals(999.0, (float) $second->gross);
        $this->assertSame(2, $run->ledgerRows()->count());

        // a dry run leaves no record
        $this->artisan('commission:daily-payout', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, DailyPayoutRun::count());

        // Commissions → Daily Payouts: the list, the run page with the per-income table and the log
        $this->actingAs(User::where('email', 'admin@lordicl.com')->firstOrFail());
        Livewire::test(ListDailyPayoutRuns::class)->assertCanSeeTableRecords([$run, $second]);
        // View = a popup with what was paid (per income, per beneficiary) and the log
        Livewire::test(ListDailyPayoutRuns::class)
            ->mountTableAction('view', $run)
            ->assertSee('Daily payout 03 Jan 2027')
            ->assertSee('Billing Margin')
            ->assertSee('LJW27DP1  Daily One');
        $paid = DailyPayoutRunResource::paidHtml($run);
        $this->assertStringContainsString('LJW27DP1', $paid);
        $this->assertStringContainsString('No member wallet', $paid);
        $this->assertStringContainsString('No Login Branch', $paid);
        // the entry tables stay on their own page
        $this->get(DailyPayoutRunResource::getUrl('entries', ['record' => $run]))->assertSuccessful()->assertSee('Sales Incentive entries');
        $this->assertStringContainsString('Failed: boom', DailyPayoutRunResource::streamsHtml(new DailyPayoutRun(['streams' => ['IC' => ['label' => 'Sales Incentive (IC)', 'error' => 'boom']]])));

        Carbon::setTestNow();
    }
}
