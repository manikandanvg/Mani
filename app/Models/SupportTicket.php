<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Support-desk ticket (board spec 2026-08-09) — a formal, assignable work item with
 * priority and a reply trail. Deliberately separate from SupportThread (live chat).
 * Sidebar surfaces this table twice: "Open Tickets" and "Closed Tickets".
 */
class SupportTicket extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'support';

    protected $guarded = [];

    protected $casts = [
        'closed_at' => 'datetime',
        'attachments' => 'array',
        'details' => 'array',             // the data of a change request (TicketDesk, 2026-12-23)
        'merged_ticket_nos' => 'array',   // numbers of the tickets folded into this one (2026-12-12 to 2026-12-16; tickets are no longer merged)
    ];

    /** False until migration 2026_12_12_000200 has run. */
    public static function hasMergedColumn(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::hasColumn('support_tickets', 'merged_ticket_nos');
    }

    public const CATEGORIES = [
        'general' => 'General',
        // User 2026-12-23: the change requests, raised through their own form (TicketDesk).
        'phone_change' => 'Mobile Number Change',
        'name_change' => 'Name Change / Correction',
        'account_transfer' => 'Switch Account to Another Person',
        'kyc_change' => 'PAN / Aadhaar / Address / Bank Change',
        'billing' => 'Billing / Invoice',
        'scheme' => 'Scheme / Contract',
        'gold_saving' => 'Gold Saving Renewal',
        'stock' => 'Stock / Order',
        'sales_return' => 'Sales Return',
        'incentive' => 'Sales Incentive / Bill Margin',
        'withdrawal' => 'Withdrawal / Payout',
        'commission' => 'Commission / Wallet',
        'old_system' => 'Old Software Balance / Stock',
        'login' => 'Login / Billing ID',
        'app' => 'Mobile App',
        'device' => 'L-BOX Device',
        // Board 2026-11-27: the two requests Head Office must act on itself.
        self::CATEGORY_CANCEL => 'Cancel Invoice/Contract',
        'settlement' => 'Settlements',
    ];

    /** A request to cancel an invoice / contract — listed on its own on the admin To-do. */
    public const CATEGORY_CANCEL = 'cancel';

    /** The requests counted on their own lines of the admin To-do. */
    public const REQUESTS = [self::CATEGORY_CANCEL, 'settlement'];

    /** Every other ticket. */
    public function scopeNotRequests($query)
    {
        return $query->where(fn ($q) => $q->whereNull('category')->orWhereNotIn('category', self::REQUESTS));
    }

    public const PRIORITIES = [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
        'urgent' => 'Urgent',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $ticket) {
            $ticket->ticket_no ??= self::nextTicketNo();
            $ticket->opened_by ??= auth()->id();
        });

        // HQ bell: a new ticket needs an owner (board 2026-08-11).
        static::created(function (self $ticket) {
            \App\Services\Push\Notifier::admins(
                'New ticket ' . $ticket->ticket_no . ($ticket->priority === 'urgent' ? ' — URGENT' : ''),
                $ticket->subject . ($ticket->member ? ' (' . $ticket->member->member_code . ')' : ''),
                url: '/admin/support-tickets?activeTab=open',
            );
        });

        // Ticket-closed acknowledgement (board 2026-08-11).
        static::updated(function (self $ticket) {
            if ($ticket->wasChanged('status') && $ticket->status === 'closed' && $ticket->member) {
                \App\Services\Push\Notifier::to($ticket->member, 'system',
                    'Ticket ' . $ticket->ticket_no . ' resolved',
                    'Your support ticket "' . $ticket->subject . '" has been closed. Reply in the app if you need anything further.',
                    route: '/tickets/' . $ticket->id,
                );
            }
        });
    }

    /** TKT-000001 … — same running-serial style as stock returns (SRV-). */
    public static function nextTicketNo(): string
    {
        $last = (int) str_replace('TKT-', '', (string) static::query()->lockForUpdate()->max('ticket_no'));
        // a number folded into another ticket is never given out again
        if (static::hasMergedColumn()) {
            $merged = static::query()->whereNotNull('merged_ticket_nos')->pluck('merged_ticket_nos')->flatten()
                ->map(fn ($no) => (int) str_replace('TKT-', '', (string) $no))->max();
            $last = max($last, (int) $merged);
        }

        return sprintf('TKT-%06d', $last + 1);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(SupportTicketReply::class, 'ticket_id');
    }

    /** The newest reply —the list shows who spoke last, so the desk sees what waits for it. */
    public function latestReply(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SupportTicketReply::class, 'ticket_id')->latestOfMany();
    }
}
