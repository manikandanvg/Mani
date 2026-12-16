<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One entry at the gate: a Premium Pass scanned, once per day of the expo. */
class ExpoAttendance extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    protected $guarded = [];

    protected $casts = ['entered_at' => 'datetime'];

    public function participant()
    {
        return $this->belongsTo(ExpoParticipant::class, 'expo_participant_id');
    }
}
