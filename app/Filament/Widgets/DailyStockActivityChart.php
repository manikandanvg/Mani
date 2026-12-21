<?php

namespace App\Filament\Widgets;

use App\Models\RedemptionInvoice;
use App\Services\BranchOrderService;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;

/**
 * Stock movement by the day (user 2026-12-22) — the daily side of the gold & silver cards:
 * QRs redeemed, stock orders raised and stock orders approved. Old-system orders are left out,
 * as on the cards. Head Office: all branches; a dealer: its own branch.
 */
class DailyStockActivityChart extends ChartWidget
{
    use Concerns\ChartPeriods;

    protected static ?string $heading = 'Redemptions & stock orders — daily';

    protected static ?int $sort = 13;

    protected static ?string $maxHeight = '300px';

    public ?string $filter = '14d';

    public static function canView(): bool
    {
        $u = auth()->user();

        return $u !== null && ! $u->isSupport();
    }

    public function getDescription(): ?string
    {
        return (auth()->user()?->isDistributor() ? __('Your branch') : __('All branches')) . ' · ' . __('count') . ' ' . $this->perWhat();
    }

    protected function getOptions(): array|RawJs|null
    {
        return $this->countOptions();
    }

    protected function getData(): array
    {
        $period = $this->period();
        $branchId = auth()->user()?->isDistributor() ? (int) auth()->user()->branch_id : null;
        $orders = fn () => DB::table('branch_order_requests')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', BranchOrderService::SOURCE_LEGACY));
        $redeemed = RedemptionInvoice::query()->whereNull('legacy_restock')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))->toBase();

        return [
            'datasets' => [
                $this->bars(__('QRs redeemed'), static::grouped($redeemed, 'invoice_date', 'COUNT(*)', $period), $period, '#059669'),
                $this->bars(__('Stock orders raised'), static::grouped($orders(), 'created_at', 'COUNT(*)', $period), $period, '#e6ad46'),
                $this->bars(__('Stock orders approved'), static::grouped($orders()->where('status', 'approved'), 'approved_at', 'COUNT(*)', $period), $period, '#2563eb'),
            ],
            'labels' => $period['labels'],
        ];
    }
}
