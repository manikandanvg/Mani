<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * A Dealer Showcase item (brochure, shop kit, diary, L-BOX …) — sold by Head Office to dealers
 * only. Not an e-com product: it is never listed on the website or in the customer app.
 */
class ShowcaseProduct extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'master';

    protected $guarded = [];

    protected $casts = [
        'mrp' => 'decimal:2',
        'selling_price' => 'decimal:2',
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }

    public function imageUrl(): ?string
    {
        return filled($this->image_path) ? Storage::disk('public')->url($this->image_path) : null;
    }

    /** "20 % off" worked out from MRP and selling price — used when no offer text was typed. */
    public function discountPct(): float
    {
        $mrp = (float) $this->mrp;

        return $mrp > 0 && (float) $this->selling_price < $mrp
            ? round(($mrp - (float) $this->selling_price) * 100 / $mrp, 0) : 0.0;
    }

    public function offerLabel(): ?string
    {
        if (filled($this->offer)) {
            return (string) $this->offer;
        }
        $pct = $this->discountPct();

        return $pct > 0 ? rtrim(rtrim(number_format($pct, 1), '0'), '.') . '% off' : null;
    }
}
