<?php

namespace App\Console\Commands;

use App\Services\Support\TicketSplitService;
use Illuminate\Console\Command;

/**
 * User 2026-12-16: brings the tickets joined by "Merge branch tickets" back as individual tickets.
 *
 *   php artisan support:split-tickets            list only
 *   php artisan support:split-tickets --apply
 */
class SupportSplitTickets extends Command
{
    protected $signature = 'support:split-tickets {--apply : split (default: list only)}';

    protected $description = 'Split merged distributor tickets back into individual tickets';

    public function handle(TicketSplitService $service): int
    {
        $merged = $service->merged();
        $rows = [];
        $stuck = [];
        foreach ($merged as $keep) {
            $plan = $service->plan($keep);
            foreach ($plan['tickets'] as $no => $t) {
                $rows[] = [$keep->ticket_no, $no, $t['category'] ?? '—', $t['status'], count($t['attachments'] ?? []),
                    count(array_keys($plan['replies'], $no, true)), $t['from_log'] ? 'log' : 'kept ticket'];
            }
            foreach ($plan['stuck'] as $no) {
                $stuck[] = "{$keep->ticket_no}: {$no}";
            }
        }
        $this->table(['Joined in', 'Ticket', 'Category', 'Status', 'Files', 'Replies', 'Details from'], $rows);
        $this->info($merged->count() . ' joined ticket(s), ' . count($rows) . ' ticket(s) to bring back.');
        if ($stuck) {
            $this->warn('Cannot be brought back: ' . implode('; ', $stuck));
        }
        if (! $this->option('apply')) {
            $this->line('List only — nothing written. Add --apply.');

            return self::SUCCESS;
        }
        $this->info('Split: ' . $merged->sum(fn ($keep) => $service->split($keep)) . ' ticket(s) brought back.');

        return self::SUCCESS;
    }
}
