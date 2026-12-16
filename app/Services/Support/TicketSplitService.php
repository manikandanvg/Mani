<?php

namespace App\Services\Support;

use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Member;
use App\Models\SupportTicket;
use App\Models\SupportTicketReply;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * User 2026-12-16: undoes "Merge branch tickets" (2026-12-12) in the data. Every number folded
 * into another ticket becomes a ticket of its own again: subject, opener and time from the line
 * it left in the conversation; distributor, category, priority, files and replies from the
 * Activity Log, which kept them as they were raised. A ticket without a log row takes the kept
 * ticket's distributor / category / priority, and its files by the time they were uploaded.
 * Plain writes: nothing is sent to anyone.
 */
class TicketSplitService
{
    /** Tickets that still hold others. @return Collection<int, SupportTicket> */
    public function merged(): Collection
    {
        return SupportTicket::hasMergedColumn()
            ? SupportTicket::whereNotNull('merged_ticket_nos')->orderBy('id')->get()->filter(fn ($t) => ! empty($t->merged_ticket_nos))->values()
            : collect();
    }

    /**
     * What each folded ticket becomes.
     *
     * @return array{tickets: array<string, array>, replies: array<int, string>, lines: int[], files: string[], stuck: string[]}
     */
    public function plan(SupportTicket $keep): array
    {
        $replies = DB::table('support_ticket_replies')->where('ticket_id', $keep->id)->orderBy('created_at')->orderBy('id')->get();
        $tickets = $lines = $stuck = $byId = [];

        foreach ($keep->merged_ticket_nos ?? [] as $no) {
            $line = $replies->first(fn ($r) => str_starts_with((string) $r->body, "[{$no}] "));
            if (! $line || SupportTicket::where('ticket_no', $no)->exists()) {
                $stuck[] = $no;   // nothing to rebuild it from, or it stands already

                continue;
            }
            $log = ActivityLog::where('subject_type', SupportTicket::class)->where('subject_label', $no)->where('action', 'created')->orderBy('id')->first();
            $was = $log ? $this->stateAtMerge($log) : [];
            $closed = ($was['status'] ?? null) === 'closed';
            if (! $closed && $keep->status === 'closed') {
                // the one reply that closed the joined ticket closed this one too
                $was = ['closed_by' => $keep->closed_by, 'closed_at' => $keep->closed_at] + $was;
                $closed = true;
            }
            $tickets[$no] = [
                'id' => $log && ! SupportTicket::whereKey($log->subject_id)->exists() ? (int) $log->subject_id : null,
                'ticket_no' => $no,
                'subject' => Str::limit(Str::after((string) $line->body, "[{$no}] "), 250, '…'),
                'attachments' => $log ? $this->files($was['attachments'] ?? null) : null,
                'category' => $log ? ($was['category'] ?? null) : $keep->category,
                'priority' => ($was['priority'] ?? null) ?: $keep->priority,
                'status' => $closed ? 'closed' : 'open',
                'member_id' => $this->existing(Member::class, $log ? ($was['member_id'] ?? null) : $keep->member_id),
                'branch_id' => $this->existing(Branch::class, ($was['branch_id'] ?? null) ?: $keep->branch_id),
                'assigned_to' => $this->existing(User::class, $was['assigned_to'] ?? null),
                'opened_by' => $line->user_id,
                'closed_by' => $closed ? $this->existing(User::class, $was['closed_by'] ?? null) : null,
                'closed_at' => $closed && ! empty($was['closed_at']) ? Carbon::parse($was['closed_at']) : null,
                'created_at' => $line->created_at,
                'updated_at' => $line->created_at,
                'from_log' => (bool) $log,
            ];
            $lines[] = (int) $line->id;
            if ($log) {
                $byId[(int) $log->subject_id] = $no;
            }
        }

        // replies written on a folded ticket before the merge go back to it; later ones stay here
        $moved = [];
        $rest = $replies->whereNotIn('id', $lines);
        ActivityLog::where('subject_type', SupportTicketReply::class)->where('action', 'created')->whereIn('subject_id', $rest->pluck('id'))
            ->get()->each(function (ActivityLog $l) use (&$moved, $byId) {
                if ($no = $byId[(int) data_get($l->details, 'attributes.ticket_id')] ?? null) {
                    $moved[(int) $l->subject_id] = $no;
                }
            });

        // files: the logged ones are known; the others go by upload time (the file name is a ULID,
        // made in the seconds before the ticket was saved)
        $left = collect($keep->attachments ?? [])->diff(collect($tickets)->pluck('attachments')->filter()->flatten())->values();
        $unlogged = collect($tickets)->where('from_log', false);
        $left = $left->reject(function ($file) use (&$tickets, $unlogged) {
            $name = pathinfo((string) $file, PATHINFO_FILENAME);
            if (! Str::isUlid($name)) {
                return false;
            }
            $at = Carbon::createFromTimestamp(\Symfony\Component\Uid\Ulid::fromString($name)->getDateTime()->getTimestamp());
            $owner = $unlogged->first(fn ($t) => ($gap = $at->diffInSeconds(Carbon::parse($t['created_at']), false)) >= 0 && $gap <= 30);
            if (! $owner) {
                return false;
            }
            $tickets[$owner['ticket_no']]['attachments'][] = $file;

            return true;
        })->values()->all();

        return ['tickets' => $tickets, 'replies' => $moved, 'lines' => $lines, 'files' => $left, 'stuck' => $stuck];
    }

    /** Take one joined ticket apart. @return int tickets brought back */
    public function split(SupportTicket $keep): int
    {
        return DB::transaction(function () use ($keep) {
            $keep = SupportTicket::whereKey($keep->id)->lockForUpdate()->firstOrFail();
            $plan = $this->plan($keep);
            if (! $plan['tickets']) {
                return 0;
            }
            $ids = [];
            foreach ($plan['tickets'] as $no => $t) {
                unset($t['from_log']);
                if (! $t['id']) {
                    unset($t['id']);
                }
                $t['attachments'] = $t['attachments'] ? json_encode(array_values($t['attachments'])) : null;
                $ids[$no] = DB::table('support_tickets')->insertGetId($t);
            }
            foreach ($plan['replies'] as $reply => $no) {
                DB::table('support_ticket_replies')->where('id', $reply)->update(['ticket_id' => $ids[$no]]);
            }
            DB::table('support_ticket_replies')->whereIn('id', $plan['lines'])->delete();

            DB::table('support_tickets')->where('id', $keep->id)->update([
                'merged_ticket_nos' => $plan['stuck'] ? json_encode($plan['stuck']) : null,
                'attachments' => $plan['files'] ? json_encode($plan['files']) : null,
            ] + $this->ownValues($keep));

            ActivityLogger::log('support', 'support_tickets_split', $keep->ticket_no . ' split back: ' . implode(', ', array_keys($ids)),
                ['subject' => $keep, 'details' => ['tickets' => array_keys($ids), 'left' => $plan['stuck']]]);

            return count($ids);
        });
    }

    /** A ticket's attributes as they stood when it was folded in: as created + every logged change. */
    protected function stateAtMerge(ActivityLog $created): array
    {
        $state = (array) data_get($created->details, 'attributes', []);
        ActivityLog::where('subject_type', SupportTicket::class)->where('subject_id', $created->subject_id)
            ->where('action', 'updated')->where('id', '>', $created->id)->orderBy('id')->get()
            ->each(function (ActivityLog $l) use (&$state) {
                foreach ((array) data_get($l->details, 'changes', []) as $key => $change) {
                    $state[$key] = $change['to'] ?? null;
                }
            });

        return $state;
    }

    /** The kept ticket's own priority / assignee / distributor, where the merge changed them and nobody has since. */
    protected function ownValues(SupportTicket $keep): array
    {
        $own = [];
        ActivityLog::where('subject_type', SupportTicket::class)->where('subject_id', $keep->id)->where('action', 'updated')->orderByDesc('id')->get()
            ->filter(fn (ActivityLog $l) => isset($l->details['changes']['merged_ticket_nos']))
            ->each(function (ActivityLog $l) use (&$own, $keep) {
                foreach (['priority', 'assigned_to', 'member_id'] as $key) {
                    $change = $l->details['changes'][$key] ?? null;
                    $now = array_key_exists($key, $own) ? $own[$key] : $keep->{$key};
                    if ($change && (string) $now === (string) ($change['to'] ?? '')) {
                        $own[$key] = $change['from'] ?? null;
                    }
                }
            });
        foreach (['assigned_to' => User::class, 'member_id' => Member::class] as $key => $class) {
            if (array_key_exists($key, $own)) {
                $own[$key] = $this->existing($class, $own[$key]);
            }
        }

        return $own;
    }

    /** @return string[]|null */
    protected function files(mixed $value): ?array
    {
        $value = is_string($value) ? json_decode($value, true) : $value;

        return is_array($value) && $value ? array_values($value) : null;
    }

    protected function existing(string $class, mixed $id): ?int
    {
        return $id && $class::whereKey($id)->exists() ? (int) $id : null;
    }
}
