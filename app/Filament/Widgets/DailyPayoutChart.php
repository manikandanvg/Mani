<?php

namespace App\Filament\Widgets;

use App\Support\Money;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;

/**
 * Dealer dashboard — the L-BOX payout cards by the day (user 2026-12-22): what members collected
 * at the branch QR and what the branch handed over.
 */
class DailyPayoutChart extends ChartWidget
{
    use Concerns\ChartPeriods;
    use Concerns\IndianChartMoney;

    protected static ?string $heading = 'L-BOX payments — daily';

    protected static ?int $sort = 6;   // right under the payout cards (sort 5)

    protected int|string|array $columnSpan = 'full';

    protected static ?string $maxHeight = '300px';

    public ?string $filter = '14d';

    public static function canView(): bool
    {
        $u = auth()->user();

        return (bool) ($u?->isDistributor() && $u->branch_id);
    }

    public function getDescription(): ?string
    {
        return trim(__('Your branch') . ' · ' . (Money::currency(Money::current())?->symbol ?? '') . ' ' . $this->perWhat());
    }

    protected function getData(): array
    {
        $period = $this->period();
        $currency = Money::current();
        $shown = fn (float $v) => Money::convert($v, $currency);
        $rows = fn () => DB::table('wallet_withdrawals')->where('branch_id', (int) auth()->user()->branch_id);

        return [
            'datasets' => [
                $this->bars(__('LBOX Collected'), static::grouped($rows()->whereNotNull('device_id')->where('status', '!=', 'cancelled'),
                    'created_at', 'SUM(amount)', $period), $period, '#2563eb', each: $shown),
                $this->bars(__('Disbursed'), static::grouped($rows()->where('status', 'disbursed'), 'disbursed_at', 'SUM(amount)', $period), $period, '#059669', each: $shown),
            ],
            'labels' => $period['labels'],
        ];
    }
}
