<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemberContract extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'contract';

    public const SOURCE_SYSTEM = 'system';

    /** Carried over from tbl_bond by `contracts:backfill-legacy`; the settlement engine skips these. */
    public const SOURCE_LEGACY = 'legacy';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
        'force_closed_on' => 'date',
        'carried_on' => 'date',
    ];

    public function bond() { return $this->belongsTo(Bond::class); }
    public function member() { return $this->belongsTo(Member::class); }
    public function plan() { return $this->belongsTo(Plan::class); }
    public function branch() { return $this->belongsTo(Branch::class); }

    /** Admin-generated settlements (board phase 2, 2026-08-28) — at most one per contract. */
    public function settlements() { return $this->hasMany(ContractSettlement::class); }

    /** Gold Saving settlement (board 2026-11-13): coins back, then a gold / silver QR. */
    public function rdSettlement() { return $this->hasOne(RdSettlement::class); }

    /** The figures of a force close (user 2026-11-25) — what the Settlements page settles from. */
    public function closure() { return $this->hasOne(ClosureSettlement::class)->latestOfMany(); }

    /** End date; G11 Gold Saving one month later (board 2026-12-09). */
    public function settlementDate(): ?\Illuminate\Support\Carbon
    {
        return \App\Services\ContractSettlementService::settlementDate($this);
    }

    /** Board 2026-12-09 (G12 Forward): the follow-on contract this one's amount was carried into. */
    public function carriedInto() { return $this->belongsTo(self::class, 'carried_into_id'); }

    /** The earlier contracts whose amount this one carries. */
    public function carriedFrom() { return $this->hasMany(self::class, 'carried_into_id'); }

    public function isCarriedOver(): bool
    {
        return $this->carried_into_id !== null;
    }

    public function isExpired(): bool
    {
        return \App\Services\ContractSettlementService::isExpired($this);
    }
}
