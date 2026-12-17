<?php

namespace App\Models;

use App\Services\SalesReturnService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One row of a branch's expo cart: a distributor's bill, pending QR or wallet money — or, for a Spot
 * Booker (a distributor who keeps the coins and comes to buy), money of the branch cash stock. From the
 * submission on (`held_at`) it is FROZEN: the QR cannot be redeemed, the bill cannot be returned
 * and the wallet money has left the wallet, so nobody uses it a second time by mistake.
 */
class ExpoEntryItem extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    public const BILL = 'bill';

    public const BILL_QR = 'bill_qr';

    public const SETTLEMENT_QR = 'settlement_qr';

    public const DIGI_WALLET = 'digi_wallet';

    public const CASH_WALLET = 'cash_wallet';

    /** Paid from the dealer's cash stock (board 2026-12-17). */
    public const SPOT_BOOKER = 'spot_booker';

    public const TYPES = [
        self::BILL => 'Invoice',
        self::BILL_QR => 'Bill QR',
        self::SETTLEMENT_QR => 'Settlement QR',
        self::DIGI_WALLET => 'Digi Wallet',
        self::CASH_WALLET => 'Cash Wallet',
        self::SPOT_BOOKER => 'Spot Booker',
    ];

    /** Any part may be taken: the dealer types how much. */
    public const WALLETS = [self::DIGI_WALLET, self::CASH_WALLET, self::SPOT_BOOKER];

    protected $guarded = [];

    protected $casts = ['lines' => 'array', 'pieces' => 'decimal:4', 'gold_grams' => 'decimal:4', 'silver_grams' => 'decimal:4',
        'amount' => 'decimal:2', 'held_at' => 'datetime'];

    public function entry()
    {
        return $this->belongsTo(ExpoEntry::class, 'expo_entry_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function qr()
    {
        return $this->belongsTo(RedeemableQr::class, 'redeemable_qr_id');
    }

    public function sale()
    {
        return $this->belongsTo(ExpoSale::class, 'expo_sale_id');
    }

    /** Frozen and not spent at the checkout yet. */
    public function scopeUnused(Builder $q): Builder
    {
        return $q->whereNotNull('held_at')->whereNull('expo_sale_id');
    }

    /** The QR of a bill — not a Gold Saving renewal or a settlement QR. */
    public static function billingQr(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->whereNull('kind')->orWhere('kind', 'billing'));
    }

    protected static function heldFor(?self $item, string $what): ?string
    {
        return $item ? $what . ' is frozen for expo ' . $item->entry?->expo?->expo_no . ' ' . $item->entry?->expo?->name
            . ' by ' . ($item->entry?->branch?->name ?? 'a branch') . '.' : null;
    }

    /** Why this QR may not be used: it is on an expo application. Null = free. */
    public static function holdOnQr(RedeemableQr $qr): ?string
    {
        return self::heldFor(self::whereNotNull('held_at')->where('redeemable_qr_id', $qr->id)->first(), 'QR ' . $qr->qr_code);
    }

    /** The same for a bill — by its own number or by the other number of the same coins (sale ↔ redemption invoice). */
    public static function holdOnBill(?string $billNo): ?string
    {
        if (blank($billNo)) {
            return null;
        }

        return self::heldFor(self::whereNotNull('held_at')->whereIn('invoice_no', SalesReturnService::sameCoins($billNo))
            ->where(fn ($w) => $w->where('type', self::BILL)
                ->orWhere(fn ($q) => $q->where('type', self::BILL_QR)->whereHas('qr', fn ($r) => self::billingQr($r))))
            ->first(), 'Bill ' . $billNo);
    }

    /** Any QR of this contract on an expo application. */
    public static function holdOnBond(?int $bondId): ?string
    {
        return $bondId ? self::heldFor(self::whereNotNull('held_at')->whereHas('qr', fn ($q) => $q->where('bond_id', $bondId))->first(), 'A QR of this contract') : null;
    }
}
