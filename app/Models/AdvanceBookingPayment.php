<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One top-up of an advance booking, with the bank reference Head Office checks it against. */
class AdvanceBookingPayment extends Model
{
    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_on' => 'date',
    ];

    protected static function booted(): void
    {
        static::saving(fn (self $p) => $p->urn_key = \App\Services\BranchOrderService::urnKey($p->urn_no));
    }

    public function booking() { return $this->belongsTo(AdvanceBooking::class, 'advance_booking_id'); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
