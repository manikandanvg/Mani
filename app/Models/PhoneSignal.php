<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One missed call or SMS an L-BOX reported from its SIM (see MissedCallVerification::signal). */
class PhoneSignal extends Model
{
    public const TYPE_CALL = 'call';

    public const TYPE_SMS = 'sms';

    public const RESULT_VERIFIED = 'verified';     // matched a pending verification

    public const RESULT_UNMATCHED = 'unmatched';   // a usable number, nothing pending for it

    public const RESULT_IGNORED = 'ignored';       // not a usable mobile number (operator / hidden)

    protected $guarded = [];

    protected $casts = ['sent_at' => 'datetime'];

    public function device()
    {
        return $this->belongsTo(Device::class);
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function verification()
    {
        return $this->belongsTo(PhoneVerification::class, 'phone_verification_id');
    }
}
