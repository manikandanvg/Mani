<?php

namespace App\Filament\Widgets;

use App\Models\RdEntry;
use App\Models\SalesInvoice;
use App\Support\Money;
use Filament\Widgets\ChartWidget;

/**
 * Sales value vs RD / Gold-Saving renewal value — one pair of bars per DAY (user 2026-12-22), or
 * per month from the selector.
 *
 * Shared by BOTH back-office logins:
 *   - Head office (super_admin) sees the figure aggregated across ALL branches.
 *   - A distributor sees only their own branch (branch_id scoped), the same way
 *     the rest of their panel is scoped.
 */
class SalesRenewalChart extends ChartWidget
{
    // Board 2026-11-15: the hover popup and the axis show Indian rupee grouping (₹1,23,45,678.00).
    use Concerns\ChartPeriods;
    use Concerns\IndianChartMoney;

    protected static ?string $heading = 'Sales & Gold Saving renewal — daily';

    protected static ?int $sort = 10;   // board 2026-08-09: all stat widgets first, charts last

    protected int|string|array $columnSpan = 'full';

    protected static ?string $maxHeight = '340px';

    public ?string $filter = '14d';

    /** Only staff who can act on this data: head office and branch distributors. */
    public static function canView(): bool
    {
        $user = auth()->user();

        return ($user?->isSuperAdmin() ?? false) || ($user?->isDistributor() ?? false);
    }

    public function getDescription(): ?string
    {
        $symbol = Money::currency(Money::current())?->symbol ?? '';
        $scope = auth()->user()?->isSuperAdmin() ? __('All branches') : __('Your branch');

        return trim("{$scope} · {$symbol} " . $this->perWhat());
    }

    protected function getData(): array
    {
        $period = $this->period();
        // Distributors are pinned to their own branch; head office sees everything.
        $branchId = auth()->user()?->isDistributor() ? auth()->user()->branch_id : null;
        // Amounts are stored in base currency; show them in the viewer's chosen currency.
        $currency = Money::current();
        $symbol = Money::currency($currency)?->symbol ?? '';
        $shown = fn (float $v) => Money::convert($v, $currency);

        $sales = static::grouped(SalesInvoice::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->toBase(), 'date', 'SUM(grand_total)', $period);
        $renewal = static::grouped(RdEntry::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->toBase(), 'paid_on', 'SUM(value)', $period);

        return [
            'datasets' => [
                $this->bars(trim("Sales value ({$symbol})"), $sales, $period, '#ab222f', each: $shown),
                $this->bars(trim("Gold Saving renewal ({$symbol})"), $renewal, $period, '#e6ad46', each: $shown),
            ],
            'labels' => $period['labels'],
        ];
    }
}
