<?php

namespace App\Console\Commands;

use App\Models\SupportTicket;
use App\Services\Support\TicketDesk;
use Illuminate\Console\Command;

/**
 * User 2026-12-23: the open tickets raised under a broad category (General, Mobile App, Billing …)
 * are put into the category their subject names — Mobile Number Change, Sales Incentive / Bill
 * Margin, Old Software Balance … — so Head Office can filter and work them by kind.
 * Never into "Cancel Invoice/Contract" or "Settlements": those are raised as such.
 *
 *   php artisan support:recategorise-tickets            list only
 *   php artisan support:recategorise-tickets --apply
 */
class SupportRecategoriseTickets extends Command
{
    protected $signature = 'support:recategorise-tickets {--apply : write the new categories (default: list only)}';

    protected $description = 'Put open tickets into the category their subject names';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $moved = TicketDesk::recategorise($apply);
        $label = fn (?string $c) => SupportTicket::CATEGORIES[$c] ?? ($c ?: '—');

        $this->table(['Ticket', 'From', 'To', 'Subject'], collect($moved)
            ->map(fn ($m, $no) => [$no, $label($m[0]), $label($m[1]), (string) str($m[2])->squish()->limit(70)])->values()->all());
        $this->table(['To', 'Tickets'], collect($moved)->countBy(fn ($m) => $label($m[1]))->sortDesc()->map(fn ($n, $to) => [$to, $n])->values()->all());
        $this->info(count($moved) . ' open ticket(s) ' . ($apply ? 'moved.' : 'would move.'));
        if (! $apply) {
            $this->line('List only — nothing written. Add --apply.');
        }

        return self::SUCCESS;
    }
}
