<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RdEntry extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'gold_saving';

    public const PAY_CASH = 'cash';

    /** Collected by the Razorpay auto-debit: no branch cash and no wallet. */
    public const PAY_ONLINE = 'online';

    /** How a renewal was paid (board 2026-12-15). The wallet modes are the ones of a sales bill. */
    public const PAY_MODES = [
        self::PAY_CASH => 'Branch Cash',
        \App\Services\SalesService::PAY_WALLET => 'Wallet',
        \App\Services\SalesService::PAY_PARTIAL => 'Partial',
        self::PAY_ONLINE => 'Auto-debit',
    ];

    protected $casts = [
        'wallet_paid' => 'decimal:2',
        'paid_on' => 'date',
        'value' => 'decimal:2',
        'due_count' => 'integer',
    ];

    public function bond()
    {
        return $this->belongsTo(Bond::class);
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    /** The distributor whose cash wallet paid it (or a part of it). */
    public function walletMember()
    {
        return $this->belongsTo(Member::class, 'wallet_member_id');
    }

    /** What came out of the branch cash stock, in the branch currency. */
    public static function branchCashPart(object $entry): float
    {
        if (($entry->payment_mode ?? self::PAY_CASH) === self::PAY_ONLINE) {
            return 0.0;
        }

        return round(max(0.0, (float) $entry->value - (float) ($entry->wallet_paid ?? 0) / ((float) ($entry->fx_rate ?? 0) ?: 1)), 2);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
