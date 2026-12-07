<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LiveRate extends Model
{
    use \App\Models\Concerns\LogsActivity;

    public const ACTIVITY_CATEGORY = 'rates';

    protected $casts = [
        'gold' => 'decimal:2',
        'silver' => 'decimal:2',
        'diamond' => 'decimal:2',
        'is_override' => 'boolean',
        'effective_at' => 'datetime',
    ];

    /** Every saved price is kept (board 2026-12-07) — the page edits one row in place. */
    protected static function booted(): void
    {
        static::saved(function (self $rate) {
            if (! \Illuminate\Support\Facades\Schema::hasTable('live_rate_history')) {
                return;
            }
            \Illuminate\Support\Facades\DB::table('live_rate_history')->insert([
                'country' => $rate->country ?: 'IN', 'gold' => (float) $rate->gold, 'silver' => (float) $rate->silver,
                'effective_at' => $rate->effective_at ?: now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /**
     * The gold and silver price of a past day, from what is on record: the price history, else
     * the price the QRs made that day (or on the nearest earlier day, up to 10 days back) were
     * frozen at. Null for a metal with no price on record.
     *
     * @return array{gold: ?float, silver: ?float}
     */
    public static function pricesOn(\Carbon\CarbonInterface $day, string $country = 'IN'): array
    {
        $end = $day->copy()->endOfDay();
        $out = ['gold' => null, 'silver' => null];
        $row = static::where('country', $country)->where('effective_at', '<=', $end)->latest('effective_at')->first();
        $hist = \Illuminate\Support\Facades\Schema::hasTable('live_rate_history')
            ? \Illuminate\Support\Facades\DB::table('live_rate_history')->where('country', $country)->where('effective_at', '<=', $end)->orderByDesc('effective_at')->first()
            : null;
        if ($hist && (! $row || $hist->effective_at > $row->effective_at)) {
            $row = $hist;
        }
        foreach (['gold', 'silver'] as $metal) {
            if ($row && (float) $row->{$metal} > 0) {
                $out[$metal] = (float) $row->{$metal};

                continue;
            }
            $qrDay = \Illuminate\Support\Facades\DB::table('redeemable_qrs')->where('qr_mode', $metal)->where('frozen_rate', '>', 0)
                ->whereBetween('priced_on', [$day->copy()->subDays(10)->toDateString(), $day->toDateString()])->max('priced_on');
            if ($qrDay) {
                $price = \Illuminate\Support\Facades\DB::table('redeemable_qrs')->where('qr_mode', $metal)->where('frozen_rate', '>', 0)
                    ->where('priced_on', $qrDay)->selectRaw('frozen_rate, count(*) n')->groupBy('frozen_rate')->orderByDesc('n')->orderByDesc('frozen_rate')->value('frozen_rate');
                $out[$metal] = $price ? (float) $price : null;
            }
        }

        return $out;
    }

    public function updatedBy() { return $this->belongsTo(User::class, 'updated_by'); }

    /**
     * Latest effective rate for a country (price history kept as separate rows).
     * Memoized with once(): request-scoped (flushed by Octane per request and by
     * the test harness per test) — the previous `static $cache` never invalidated,
     * serving stale rates to queue workers/tests and forcing callers into
     * hand-rolled fresh queries (ChargeResolver, RedemptionService).
     */
    public static function latestFor(string $country = 'IN'): ?self
    {
        return once(fn () => static::where('country', $country)->latest('effective_at')->first());
    }

    /** The metal rate for a branch's region — quoted natively in that region's currency. */
    public static function forBranch(Branch $branch): ?self
    {
        return static::latestFor($branch->country ?: 'IN');
    }
}
