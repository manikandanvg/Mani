<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Jewellery bought at an expo: paid with what was frozen for it, the balance collected on the spot. */
class ExpoSale extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'sales';

    /** The buyer's own cash wallet (user 2026-12-24) — for all of the balance or a part of it, as on a bill. */
    public const WALLET = 'wallet';

    /**
     * The cash stock of the buyer's branch (board 2026-12-25): the dealer collects the money from the
     * distributor on its own and the balance leaves its cash stock — all of it or a part, like the wallet.
     */
    public const STOCK = 'cash_stock';

    public const MODES = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'bank' => 'Bank transfer',
        'gold' => 'Gold', 'silver' => 'Silver',   // metal handed over at the counter, at its rupee value (user 2026-12-24)
        self::WALLET => "Distributor's cash wallet", self::STOCK => 'Branch cash stock'];

    protected $guarded = [];

    protected $casts = ['total' => 'decimal:2', 'credit_used' => 'decimal:2', 'collected' => 'decimal:2', 'cash_returned' => 'decimal:2', 'payments' => 'array', 'paid_with' => 'array',
        'otp_verified_at' => 'datetime', 'cancelled_at' => 'datetime'];

    protected static function booted(): void
    {
        static::created(fn (self $s) => $s->forceFill(['sale_no' => 'EXS-' . str_pad((string) $s->id, 4, '0', STR_PAD_LEFT)])->saveQuietly());
    }

    /** What the balance took from the buyer's cash wallet. */
    public function walletPaid(): float
    {
        return round((float) collect($this->payments)->where('mode', self::WALLET)->sum('amount'), 2);
    }

    /** What the balance took from the branch cash stock. */
    public function stockPaid(): float
    {
        return round((float) collect($this->payments)->where('mode', self::STOCK)->sum('amount'), 2);
    }

    /** A joint bill (user 2026-12-27): paid with the rows of several distributors of one branch, each named in `paid_with`. */
    public function joint(): bool
    {
        return collect($this->paid_with)->contains(fn ($i) => isset($i['member_id']));
    }

    /**
     * What the checkout put into cash wallets because a bill / QR was worth more than the jewellery:
     * the buyer's — on a joint bill, the wallet of each row's owner. @return array<int, float>  member id => rupees
     */
    public function backs(): array
    {
        if (! $this->joint()) {
            return (float) $this->cash_returned > 0 ? [(int) $this->member_id => (float) $this->cash_returned] : [];
        }

        return collect($this->paid_with)->filter(fn ($i) => isset($i['member_id']) && (float) ($i['back'] ?? 0) > 0)->groupBy('member_id')
            ->map(fn ($rows) => round((float) $rows->sum('back'), 2))->all();
    }

    /** "Cash", "UPI" … — the branch cash stock by the name of the branch. */
    public function modeLabel(?string $mode): string
    {
        return $mode === self::STOCK && $this->branch ? $this->branch->name . ' cash stock' : (self::MODES[$mode] ?? (string) $mode);
    }

    /** For the tax invoice: "Bill QR ₹25,000 + Cash ₹400 + Gold ₹130". */
    public function paidBy(): string
    {
        return collect($this->paid_with)->filter(fn ($i) => (float) $i['amount'] > 0)->map(fn ($i) => trim(preg_replace('/\s+\S*$/', '', $i['label']) ?: $i['label']) . ' ₹' . \App\Support\Money::group((float) $i['amount']))
            ->merge(collect($this->payments)->map(fn ($p) => $this->modeLabel($p['mode']) . ' ₹' . \App\Support\Money::group((float) $p['amount'])))->implode(' + ') ?: 'Paid';
    }

    /** For the tax invoice: the sale number and every payment reference typed at the counter. */
    public function paymentReferences(): string
    {
        return collect([$this->sale_no])->merge(collect($this->payments)->filter(fn ($p) => filled($p['reference'] ?? null))
            ->map(fn ($p) => $this->modeLabel($p['mode']) . ': ' . $p['reference']))->implode(' · ');
    }

    public function expo()
    {
        return $this->belongsTo(Expo::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function member()
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    public function lines()
    {
        return $this->hasMany(ExpoSaleLine::class);
    }

    /** The Head Office tax invoice of this checkout — cancelled together with it. */
    public function invoice()
    {
        return $this->hasOne(RedemptionInvoice::class)->withTrashed();
    }

    /** The frozen bills / QRs / wallets it was paid with. */
    public function items()
    {
        return $this->hasMany(ExpoEntryItem::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
