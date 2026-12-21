<?php

namespace App\Filament\Widgets\Concerns;

use Filament\Support\RawJs;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard bar charts by the DAY (user 2026-12-22): every chart opens on the last 14 days, one
 * bar per day, and the selector widens it to 30 days or to months.
 */
trait ChartPeriods
{
    protected function getFilters(): ?array
    {
        return [
            '7d' => __('Last 7 days'),
            '14d' => __('Last 14 days'),
            '30d' => __('Last 30 days'),
            '3' => __('Last 3 months'),
            '6' => __('Last 6 months'),
            '12' => __('Last 12 months'),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array{unit: string, keys: array<int, string>, labels: array<int, string>, from: string}  unit = day | month */
    protected function period(): array
    {
        $filter = array_key_exists((string) $this->filter, $this->getFilters()) ? (string) $this->filter : '14d';
        $n = (int) $filter;
        $keys = $labels = [];
        if (str_ends_with($filter, 'd')) {
            for ($i = $n - 1; $i >= 0; $i--) {
                $day = now()->subDays($i);
                $keys[] = $day->toDateString();
                $labels[] = $day->format('d M');
            }

            return ['unit' => 'day', 'keys' => $keys, 'labels' => $labels, 'from' => $keys[0]];
        }
        for ($i = $n - 1; $i >= 0; $i--) {
            $month = now()->subMonthsNoOverflow($i)->startOfMonth();
            $keys[] = $month->format('Y-m');
            $labels[] = $month->format('M Y');
        }

        return ['unit' => 'month', 'keys' => $keys, 'labels' => $labels, 'from' => $keys[0] . '-01'];
    }

    public function perWhat(): string
    {
        return $this->period()['unit'] === 'day' ? __('per day') : __('per month');
    }

    /**
     * One figure per day / month of $dateColumn.
     *
     * @param  string  $aggregate  SQL: COUNT(*), SUM(amount) …
     * @return array<string, float>  [Y-m-d | Y-m => figure]
     */
    protected static function grouped($query, string $dateColumn, string $aggregate, array $period): array
    {
        $bucket = match (true) {
            $period['unit'] === 'day' => "DATE({$dateColumn})",
            DB::connection()->getDriverName() === 'sqlite' => "strftime('%Y-%m', {$dateColumn})",
            default => "DATE_FORMAT({$dateColumn}, '%Y-%m')",
        };

        return $query->whereNotNull($dateColumn)->whereDate($dateColumn, '>=', $period['from'])
            ->selectRaw("{$bucket} as bucket, {$aggregate} as total")->groupBy('bucket')->get()
            ->mapWithKeys(fn ($r) => [substr((string) $r->bucket, 0, $period['unit'] === 'day' ? 10 : 7) => (float) $r->total])->all();
    }

    /** One set of bars. */
    protected function bars(string $label, array $figures, array $period, string $colour, ?string $stack = null, ?callable $each = null): array
    {
        return array_filter([
            'label' => $label,
            'data' => array_map(fn ($k) => round($each ? $each((float) ($figures[$k] ?? 0)) : (float) ($figures[$k] ?? 0), 2), $period['keys']),
            'backgroundColor' => $colour,
            'borderColor' => $colour,
            'borderWidth' => 0,
            'borderRadius' => 3,
            'maxBarThickness' => 36,
            'stack' => $stack,
        ], fn ($v) => $v !== null);
    }

    /** Charts that count things: whole numbers on the axis. A money chart takes IndianChartMoney instead. */
    protected function countOptions(): RawJs
    {
        // SINGLE-quoted JS strings only — see IndianChartMoney.
        return RawJs::make(<<<'JS'
            {
                interaction: { mode: 'index', intersect: false },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
            }
        JS);
    }
}
