<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A branch's application for an expo: the cart of its distributors and the people it brings. One per branch and expo. */
class ExpoEntry extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    /** Taken back by the dealer to correct it: what was frozen stays frozen until it is removed. */
    public const CORRECTING = 'correcting';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::DRAFT => 'Draft',
        self::SUBMITTED => 'Waiting for approval',
        self::CORRECTING => 'Being corrected by the dealer',
        self::APPROVED => 'Approved',
        self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled',
    ];

    public const COLORS = [self::SUBMITTED => 'warning', self::CORRECTING => 'info', self::APPROVED => 'success',
        self::REJECTED => 'danger', self::CANCELLED => 'danger'];

    /** The dealer may change the cart and the people. */
    public const EDITABLE = [self::DRAFT, self::CORRECTING, self::REJECTED];

    /** Counted for the expo: its people are coming. */
    public const COUNTED = [self::SUBMITTED, self::CORRECTING, self::APPROVED];

    protected $guarded = [];

    protected $attributes = ['status' => self::DRAFT, 'revision' => 0];

    protected $casts = ['submitted_at' => 'datetime', 'decided_at' => 'datetime', 'revision' => 'integer'];

    public function expo()
    {
        return $this->belongsTo(Expo::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function items()
    {
        return $this->hasMany(ExpoEntryItem::class)->orderBy('id');
    }

    public function people()
    {
        return $this->hasMany(ExpoParticipant::class)->orderBy('id');
    }

    public function submittedBy()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decidedBy()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
