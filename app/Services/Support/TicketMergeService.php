<?php

namespace App\Services\Support;

use App\Models\SupportTicket;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Merge branch tickets" (user 2026-12-12) — the ticket twin of "Merge duplicate chats": the
 * tickets of one BRANCH (branch_id) are folded into ONE ticket. The ticket that stays is the
 * branch's first open one (its first ticket when all are closed). Each ticket folded in leaves
 * its number on the kept ticket (merged_ticket_nos), its request as a line of the conversation
 * at the time it was raised, its replies and its files. Nothing is sent to anyone.
 */
class TicketMergeService
{
    /**
     * Branches holding more than one OPEN ticket (with $withClosed: more than one ticket at all),
     * each with its tickets oldest first.
     *
     * @return Collection<int, Collection<int, SupportTicket>>
     */
    public function groups(bool $withClosed = false): Collection
    {
        return SupportTicket::whereNotNull('branch_id')
            ->when(! $withClosed, fn ($q) => $q->where('status', 'open'))
            ->orderBy('id')->get()
            ->groupBy('branch_id')->filter(fn ($g) => $g->count() > 1)->values();
    }

    /**
     * Fold one branch's tickets into one. @return int tickets removed
     *
     * @param  Collection<int, SupportTicket>  $tickets
     */
    public function merge(Collection $tickets): int
    {
        $tickets = $tickets->sortBy('id')->values();
        $keep = $tickets->firstWhere('status', 'open') ?? $tickets->first();
        $rest = $tickets->filter(fn (SupportTicket $t) => $t->id !== $keep->id
            && $keep->branch_id && (int) $t->branch_id === (int) $keep->branch_id)->values();
        if ($rest->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($keep, $rest) {
            $nos = collect($keep->merged_ticket_nos ?? []);
            $files = collect($keep->attachments ?? []);

            foreach ($rest as $t) {
                // the request itself becomes a line of the conversation, at the time it was raised
                // (a plain insert: no "reply on your ticket" push goes out for it)
                DB::table('support_ticket_replies')->insert([
                    'ticket_id' => $keep->id,
                    'user_id' => $t->opened_by,
                    'body' => '[' . $t->ticket_no . '] ' . $t->subject,
                    'created_at' => $t->created_at,
                    'updated_at' => $t->created_at,
                ]);
                DB::table('support_ticket_replies')->where('ticket_id', $t->id)->update(['ticket_id' => $keep->id]);

                $nos = $nos->merge($t->merged_ticket_nos ?? [])->push($t->ticket_no);
                $files = $files->merge($t->attachments ?? []);
            }

            $all = $rest->concat([$keep]);
            $open = $all->where('status', 'open');
            $live = $open->isNotEmpty() ? $open : $all;   // what still waits decides category / priority
            $rank = array_flip(array_keys(SupportTicket::PRIORITIES));

            $keep->forceFill([
                'merged_ticket_nos' => $nos->filter()->unique()->sort()->values()->all(),
                'attachments' => $files->filter()->unique()->values()->all() ?: null,
                'subject' => Str::limit($keep->subject, 200, '…'),
                // a cancel / settlement request must stay on Head Office's To-do
                'category' => $live->contains('category', SupportTicket::CATEGORY_CANCEL) ? SupportTicket::CATEGORY_CANCEL
                    : ($live->contains('category', 'settlement') ? 'settlement' : $keep->category),
                'priority' => $live->sortByDesc(fn (SupportTicket $t) => $rank[$t->priority] ?? 0)->first()->priority,
                'assigned_to' => $keep->assigned_to ?: $live->pluck('assigned_to')->filter()->first(),
                'member_id' => $keep->member_id ?: $all->pluck('member_id')->filter()->first(),
            ])->save();

            $ids = $rest->pluck('id')->all();
            SupportTicket::whereIn('id', $ids)->delete();

            return count($ids);
        });
    }

    /** Merge every branch's tickets. @return array{branches:int, removed:int} */
    public function mergeAll(bool $withClosed = false): array
    {
        $groups = $this->groups($withClosed);
        $removed = $groups->sum(fn ($g) => $this->merge($g));
        if ($removed) {
            \App\Services\Activity\ActivityLogger::log('support', 'support_tickets_merged',
                "{$removed} ticket(s) of {$groups->count()} branch(es) merged into one ticket each",
                ['details' => ['branches' => $groups->count(), 'removed' => $removed, 'with_closed' => $withClosed]]);
        }

        return ['branches' => $groups->count(), 'removed' => $removed];
    }
}
