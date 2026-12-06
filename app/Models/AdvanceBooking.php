<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Advance booking (board 2026-12-02): a dealer holds money with Head Office towards gold,
 * silver or cash stock and tops it up until the target is collected. Head Office approves only
 * a fully collected booking (the stock is then allocated at the rate of the approval day) or
 * rejects it (the money goes back to the branch Digi cash).
 */
class AdvanceBooking extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'orders';

    public const STATUS_OPEN = 'open';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const KINDS = ['gold' => 'Gold', 'silver' => 'Silver', 'cash' => 'Cash stock'];

    /** What a NEW booking may be for (user 2026-12-06: gold and silver removed). */
    public const BOOKABLE = ['cash' => 'Cash stock'];

    protected $guarded = [];

    protected $casts = [
        'target_amount' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'rate' => 'decimal:2',
        'grams' => 'decimal:4',
        'pieces' => 'decimal:4',
        'refunded_amount' => 'decimal:2',
        'decided_at' => 'datetime',
    ];

    public function branch() { return $this->belongsTo(Branch::class); }

    public function catalogProduct() { return $this->belongsTo(CatalogProduct::class); }

    public function payments() { return $this->hasMany(AdvanceBookingPayment::class); }

    public function orderRequest() { return $this->belongsTo(BranchOrderRequest::class, 'order_request_id'); }

    public function requester() { return $this->belongsTo(User::class, 'requested_by'); }

    public function decider() { return $this->belongsTo(User::class, 'decided_by'); }

    /** Still to be collected before Head Office can approve. */
    public function balance(): float
    {
        return max(0.0, round((float) $this->target_amount - (float) $this->paid_amount, 2));
    }

    public function isFullyPaid(): bool
    {
        return $this->balance() <= 0.004;
    }
}
