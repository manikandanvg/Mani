<?php

namespace App\Services\Geocode;

use App\Models\Branch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Store locator pin of a branch, taken from its PINCODE (board 2026-12-02): a free-text branch
 * address rarely resolves on the map, the pincode nearly always does. The centre of the
 * pincode area is used; branches sharing a pincode share the answer (cached). When the pincode
 * finds nothing, the city + pincode and then the full address are tried.
 */
class BranchLocator
{
    public function __construct(protected Geocoder $geocoder)
    {
    }

    /** @return array{lat: float, lng: float}|null */
    public function forPincode(?string $pincode): ?array
    {
        $pin = preg_replace('/\D/', '', (string) $pincode);
        if (strlen($pin) !== 6) {
            return null;
        }
        $hit = Cache::get('branch-locator:pin:' . $pin);
        if (is_array($hit)) {
            return $hit;
        }

        $coords = null;
        if (config('services.geocode.driver', 'nominatim') === 'nominatim') {
            try {
                $endpoint = rtrim((string) (config('services.geocode.endpoint') ?: 'https://nominatim.openstreetmap.org'), '/');
                $res = Http::withOptions(['verify' => app_ca()])
                    ->withHeaders(['User-Agent' => config('services.geocode.user_agent', 'LordICL Store Locator')])
                    ->timeout(20)
                    ->get($endpoint . '/search', ['postalcode' => $pin, 'countrycodes' => config('services.geocode.country', 'in'), 'format' => 'json', 'limit' => 1])
                    ->json();
                if (! empty($res[0]['lat']) && ! empty($res[0]['lon'])) {
                    $coords = ['lat' => (float) $res[0]['lat'], 'lng' => (float) $res[0]['lon']];
                }
            } catch (\Throwable) {
                $coords = null;
            }
        }
        $coords ??= $this->geocoder->geocode($pin . ', India');

        if ($coords) {
            Cache::forever('branch-locator:pin:' . $pin, $coords);
        }

        return $coords;
    }

    /** Find the pin of a branch and save it. Returns how it was found, or null. */
    public function locate(Branch $branch): ?string
    {
        $how = 'pincode';
        $coords = $this->forPincode($branch->pincode);
        if (! $coords && (filled($branch->city) || filled($branch->address))) {
            $how = 'address';
            $coords = $this->geocoder->geocode(implode(', ', array_filter([$branch->city, $branch->pincode, 'India'])))
                ?? $this->geocoder->geocode(implode(', ', array_filter([$branch->address, $branch->city, $branch->pincode, 'India'])));
        }
        if (! $coords) {
            Cache::put('branch-locator:miss:' . $branch->getKey(), 1, now()->addDay());

            return null;
        }
        // write without re-firing the model's saved hook
        Branch::withoutEvents(fn () => Branch::whereKey($branch->getKey())->update(['latitude' => $coords['lat'], 'longitude' => $coords['lng']]));

        return $how;
    }

    /** Branches the store locator cannot place yet. */
    public static function missing()
    {
        return Branch::query()->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('latitude')->orWhere('latitude', 0))
            ->where(fn ($w) => $w->where(fn ($p) => $p->whereNotNull('pincode')->where('pincode', '<>', ''))
                ->orWhere(fn ($c) => $c->whereNotNull('city')->where('city', '<>', '')));
    }
}
