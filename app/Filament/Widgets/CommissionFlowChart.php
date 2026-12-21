<?php

namespace App\Filament\Widgets;

use App\Models\ResellerCommission;
use App\Support\Money;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * HQ dashboard — commissions day by day, BOOKED against DISBURSED (board 2026-11-15; bars by the
 * day, user 2026-12-22):
 *
 *   IC            commission_ledger type IC   booked on earned_on · disbursed on paid_on
 *   Level         commission_ledger type GAP  (the monthly level income)
 *   CBC           cbc_entries                 booked on the coupon date (never a future one)
 *   Bill margin   reseller_commissions        booked on the bill date (payable rows only —
 *                                             the old system paid everything up to 22-10-2026)
 *
 * Two bars a day: what was booked (solid) and what the Commission Approval marked paid (light),
 * each piled up from the four streams. The legend toggles any of them.
 */
class CommissionFlowChart extends ChartWidget
{
    use Concerns\ChartPeriods;
    use Concerns\IndianChartMoney;

    protected static ?string $heading = 'Commissions — booked vs disbursed';

    protected static ?int $sort = 11;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $maxHeight = '380px';

    public ?string $filter = '14d';

    protected bool $stacked = true;

    public static function canView(): bool
    {
        $u = auth()->user();

        return $u !== null && ! $u->isDistributor() && ! $u->isSupport();
    }

    public function getDescription(): ?string
    {
        return __('All branches') . ' · ' . __('gross') . ' ' . $this->perWhat();
    }

    protected function getData(): array
    {
        $period = $this->period();
        $currency = Money::current();

        $series = Cache::remember("hq-commission-flow:{$period['from']}:{$period['unit']}:" . now()->format('Y-m-d-H'), 900, function () use ($period) {
            $today = now()->toDateString();
            $ledger = fn (string $type) => DB::table('commission_ledger')->where('type', $type);
            $cbc = fn () => DB::table('cbc_entries');
            $margin = fn () => ResellerCommission::query()->where('com_type_id', ResellerCommission::COM_BILL_MARGIN)->payable()->toBase();

            return [
                'IC booked' => static::grouped($ledger('IC'), 'earned_on', 'SUM(amount)', $period),
                'CBC booked' => static::grouped($cbc()->whereDate('cbc_date', '<=', $today), 'cbc_date', 'SUM(worth)', $period),
                'Level booked' => static::grouped($ledger('GAP'), 'earned_on', 'SUM(amount)', $period),
                'Bill margin booked' => static::grouped($margin(), 'bill_date', 'SUM(com_value)', $period),
                'IC disbursed' => static::grouped($ledger('IC')->where('status', 'paid'), 'paid_on', 'SUM(amount)', $period),
                'CBC disbursed' => static::grouped($cbc()->where('status', 'paid'), 'paid_on', 'SUM(worth)', $period),
                'Level disbursed' => static::grouped($ledger('GAP')->where('status', 'paid'), 'paid_on', 'SUM(amount)', $period),
                'Bill margin disbursed' => static::grouped($margin()->where('status', 'paid'), 'paid_on', 'SUM(com_value)', $period),
            ];
        });

        // one colour per stream; booked = solid, disbursed = the same colour, lighter
        $colours = ['IC' => '#ab222f', 'CBC' => '#e6ad46', 'Level' => '#2563eb', 'Bill margin' => '#059669'];
        $datasets = [];
        foreach ($series as $label => $figures) {
            $paid = str_contains($label, 'disbursed');
            $colour = ($colours[trim(str_replace(['booked', 'disbursed'], '', $label))] ?? '#6b7280') . ($paid ? '80' : '');
            $datasets[] = $this->bars(__($label), $figures, $period, $colour, $paid ? 'disbursed' : 'booked', fn (float $v) => Money::convert($v, $currency));
        }

        return ['datasets' => $datasets, 'labels' => $period['labels']];
    }
}
