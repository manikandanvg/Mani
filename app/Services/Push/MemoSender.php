<?php

namespace App\Services\Push;

use App\Models\Memo;
use Illuminate\Support\Facades\DB;

/**
 * Sends a memo's push + inbox message in the background (board 2026-12-04).
 *
 * A memo to "All distributors" reaches thousands of phones — one push request each — so it
 * cannot be sent inside the page request that saves it. Saving QUEUES the memo; this class sends
 * it member by member in id order and writes down the last member handled after every batch, so
 * a run that is stopped (time limit, restart, lost connection) carries on from there and nobody
 * receives the memo twice.
 *
 * Small audiences (up to INSTANT_LIMIT phones) are still sent at once from the page.
 */
class MemoSender
{
    /** Up to this many phones, the page sends the memo itself. */
    public const INSTANT_LIMIT = 100;

    public const BATCH = 100;

    /** The distributors of the memo's audience who use the app (they are the ones who receive it). */
    public static function recipients(Memo $memo)
    {
        return $memo->audienceQuery()->where('status', 'active')->whereHas('deviceTokens');
    }

    /** Queue a memo for sending (first send, or "Send again"). */
    public static function queue(Memo $memo): void
    {
        $memo->update(['send_status' => 'queued', 'send_cursor' => 0, 'sent_count' => 0, 'sent_at' => null, 'send_started_at' => null]);
    }

    /**
     * Send, or carry on sending. Stops when everyone is done or $maxSeconds have passed.
     *
     * @return array{sent: int, done: bool}  sent = phones' owners reached in THIS run
     */
    public function send(Memo $memo, ?int $maxSeconds = null): array
    {
        // one sender at a time per memo: the timer and a console run must not both take it
        $claimed = DB::table('memos')->where('id', $memo->id)->whereIn('send_status', ['queued', 'sending'])
            ->where(fn ($q) => $q->where('send_status', 'queued')->orWhereNull('send_started_at')->orWhere('send_started_at', '<', now()->subMinutes(10)))
            ->update(['send_status' => 'sending', 'send_started_at' => now()]);
        if (! $claimed) {
            return ['sent' => 0, 'done' => $memo->fresh()->send_status === 'sent'];
        }
        $memo->refresh();

        $started = microtime(true);
        $sent = 0;
        while (true) {
            $members = self::recipients($memo)->where('members.id', '>', (int) $memo->send_cursor)
                ->orderBy('members.id')->limit(self::BATCH)->get();
            if ($members->isEmpty()) {
                $memo->update(['send_status' => 'sent', 'sent_at' => now(), 'send_started_at' => null]);

                return ['sent' => $sent, 'done' => true];
            }
            foreach ($members as $member) {
                Notifier::to($member, 'memo', (string) $memo->title, (string) $memo->body, route: '/inbox');
                $sent++;
            }
            // written down after every batch: a stop here loses nothing and repeats nothing
            $memo->update(['send_cursor' => $members->last()->id, 'sent_count' => (int) $memo->sent_count + $members->count(),
                'send_started_at' => now()]);

            if ($maxSeconds !== null && microtime(true) - $started >= $maxSeconds) {
                $memo->update(['send_started_at' => null]);   // free for the next run to carry on

                return ['sent' => $sent, 'done' => false];
            }
        }
    }
}
