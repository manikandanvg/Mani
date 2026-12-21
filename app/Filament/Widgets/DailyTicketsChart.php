<?php

namespace App\Filament\Widgets;

use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\DB;

/** Support dashboard — tickets opened and closed by the day (user 2026-12-22). */
class DailyTicketsChart extends ChartWidget
{
    use Concerns\ChartPeriods;

    protected static ?string $heading = 'Tickets — daily';

    protected static ?int $sort = -3;   // right under the support cards (sort -4)

    protected int|string|array $columnSpan = 'full';

    protected static ?string $maxHeight = '300px';

    public ?string $filter = '14d';

    public static function canView(): bool
    {
        return auth()->user()?->isSupport() ?? false;
    }

    public function getDescription(): ?string
    {
        return __('count') . ' ' . $this->perWhat();
    }

    protected function getOptions(): array|RawJs|null
    {
        return $this->countOptions();
    }

    protected function getData(): array
    {
        $period = $this->period();
        $tickets = fn () => DB::table('support_tickets');

        return [
            'datasets' => [
                $this->bars(__('Opened'), static::grouped($tickets(), 'created_at', 'COUNT(*)', $period), $period, '#e6ad46'),
                $this->bars(__('Closed'), static::grouped($tickets()->where('status', 'closed'), 'closed_at', 'COUNT(*)', $period), $period, '#059669'),
            ],
            'labels' => $period['labels'],
        ];
    }
}
