<?php

namespace App\Filament\Widgets;

use App\Models\Bond;
use App\Models\Member;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

/**
 * New distributors and new bills, day by day (user 2026-12-22) — the daily side of the
 * "Today's Newbie" / "Bills" cards. Head Office: all branches; a dealer: its own branch.
 */
class DailyJoiningsChart extends ChartWidget
{
    use Concerns\ChartPeriods;

    protected static ?string $heading = 'New distributors & bills — daily';

    protected static ?int $sort = 12;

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
        $own = fn ($q) => $q->when($branchId !== null, fn ($w) => $w->where('branch_id', $branchId));

        return [
            'datasets' => [
                $this->bars(__('New distributors'), static::grouped($own(Member::query())->toBase(), 'joined_on', 'COUNT(*)', $period), $period, '#2563eb'),
                $this->bars(__('Bills'), static::grouped($own(Bond::query())->toBase(), 'bond_date', 'COUNT(*)', $period), $period, '#ab222f'),
            ],
            'labels' => $period['labels'],
        ];
    }
}
