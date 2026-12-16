<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A person a branch brings to an expo — always a distributor. `charged_at` = the fee left the branch cash stock. */
class ExpoParticipant extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    protected $guarded = [];

    protected $casts = ['fee' => 'decimal:2', 'charged_at' => 'datetime', 'pass_issued_at' => 'datetime'];

    protected $hidden = ['pass_code'];

    public function entry()
    {
        return $this->belongsTo(ExpoEntry::class, 'expo_entry_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function attendances()
    {
        return $this->hasMany(ExpoAttendance::class);
    }
}
