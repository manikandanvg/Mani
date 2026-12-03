<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One app install (items 16/17b): phone + distributor + device uid + biometric flags. */
class MobileDevice extends Model
{
    protected $guarded = [];

    protected $hidden = ['public_key'];

    protected $casts = [
        'biometric_enabled' => 'boolean',
        'last_seen_at' => 'datetime',
        // trusted device (board 2026-12-03)
        'key_hardware' => 'boolean',
        'key_ok' => 'boolean',
        'screen_lock' => 'boolean',
        'integrity' => 'array',
        'integrity_checked_at' => 'datetime',
        'trust_ok' => 'boolean',
        'trust_checked_at' => 'datetime',
    ];

    public function member() { return $this->belongsTo(Member::class); }
}
