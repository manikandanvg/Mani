<?php

namespace App\Console\Commands;

use App\Models\Memo;
use App\Services\Push\MemoSender;
use Illuminate\Console\Command;

/**
 * Board 2026-12-04 — send memos (push + inbox) from the console / the server's timer.
 *
 *   php artisan memo:send                 # every memo waiting to be sent (what the timer runs)
 *   php artisan memo:send 12              # memo 12, carrying on from where it stopped
 *   php artisan memo:send 12 --again      # send memo 12 to its whole audience once more
 *   php artisan memo:send --list          # what is waiting, and how far each has got
 *   php artisan memo:send --max-time=50   # stop after 50 seconds (the timer's setting)
 */
class MemoSend extends Command
{
    protected $signature = 'memo:send {memo? : Memo id (default: every memo waiting)}
        {--again : Send the memo to its whole audience once more}
        {--list : Only list the memos waiting to be sent}
        {--max-time= : Stop after this many seconds and carry on at the next run}';

    protected $description = 'Send queued memos to distributors\' phones (push + inbox), resumable';

    public function handle(MemoSender $sender): int
    {
        if ($this->option('list')) {
            $rows = Memo::whereIn('send_status', ['queued', 'sending'])->orderBy('id')->get();
            $this->table(['#', 'Title', 'Sent to', 'State', 'Reached so far', 'Still to go'], $rows->map(fn (Memo $m) => [
                $m->id, mb_substr((string) $m->title, 0, 40), $m->audienceLabel(), $m->send_status, $m->sent_count,
                MemoSender::recipients($m)->where('members.id', '>', (int) $m->send_cursor)->count(),
            ]));
            $this->line($rows->isEmpty() ? 'Nothing is waiting.' : $rows->count() . ' memo(s) waiting.');

            return self::SUCCESS;
        }

        $max = $this->option('max-time') !== null ? max(1, (int) $this->option('max-time')) : null;
        $started = microtime(true);

        if ($id = $this->argument('memo')) {
            $memo = Memo::find($id);
            if (! $memo) {
                $this->error("Memo {$id} not found.");

                return self::FAILURE;
            }
            if ($this->option('again')) {
                MemoSender::queue($memo);
            } elseif ($memo->send_status === 'sent') {
                $this->warn("Memo {$id} was already sent to {$memo->sent_count} distributor(s). Add --again to send it once more.");

                return self::SUCCESS;
            }
            $memos = collect([$memo]);
        } else {
            $memos = Memo::whereIn('send_status', ['queued', 'sending'])->orderBy('id')->get();
        }

        foreach ($memos as $memo) {
            $left = $max !== null ? (int) max(1, $max - (microtime(true) - $started)) : null;
            $r = $sender->send($memo, $left);
            $memo->refresh();
            $this->info("Memo {$memo->id} \"" . mb_substr((string) $memo->title, 0, 40) . "\": {$r['sent']} sent now, {$memo->sent_count} in all — "
                . ($r['done'] ? 'finished' : 'carries on at the next run'));
            if ($max !== null && microtime(true) - $started >= $max) {
                break;
            }
        }
        if ($memos->isEmpty()) {
            $this->line('Nothing is waiting.');
        }

        return self::SUCCESS;
    }
}
