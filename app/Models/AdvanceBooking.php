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

    /** Board 2026-12-08: the value booked is the scheme's minimum × 1 … this. */
    public const MAX_MULTIPLE = 10;

    /** Board 2026-12-08: the advance paid with the booking is at least this % of the value booked. */
    public const ADVANCE_PCT = 10;

    protected $guarded = [];

    /**
     * The values a scheme may be booked at: its minimum × 1 … 10, never above its own ceiling.
     *
     * @return array<int, float> multiple => value
     */
    public static function valuesFor(?Plan $plan): array
    {
        $min = round((float) ($plan?->min_value ?? 0), 2);
        $max = (float) ($plan?->max_value ?? 0);
        $out = [];
        for ($k = 1; $min > 0 && $k <= self::MAX_MULTIPLE; $k++) {
            $value = round($min * $k, 2);
            if ($max > 0 && $value > $max + 0.004) {
                break;
            }
            $out[$k] = $value;
        }

        return $out;
    }

    /** The least that is paid with a booking of this value. */
    public static function advanceFor(float $value): float
    {
        return round($value * self::ADVANCE_PCT / 100, 2);
    }

    public function plan() { return $this->belongsTo(Plan::class); }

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
