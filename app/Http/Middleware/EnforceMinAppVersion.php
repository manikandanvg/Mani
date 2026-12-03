<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Minimum app version (board 2026-12-03): Head Office sets the oldest app version allowed to use
 * the system (admin → Mobile Registry → "Minimum app version"). From 3.11.17 the app names its
 * version on every request (X-App-Version); an older build sends nothing and so counts as old.
 *
 * A request that is too old is answered 401 — every build, old ones included, signs itself out
 * on a 401 — with a message telling the distributor to update. Signing in again is refused the
 * same way, so an old build cannot get back in.
 *
 * Only the app's own traffic is judged: a request that carries a login token, and the sign-in
 * endpoints. Public reads (rates, products, pages) and the L-BOX device API are left alone.
 * No minimum set = the gate is off.
 */
class EnforceMinAppVersion
{
    public const GROUP = 'app';

    public const KEY = 'min_version';

    public const MESSAGE = 'This version of LORDICL is no longer supported. Please update the app from the Play Store to continue.';

    public const STORE_URL = 'https://play.google.com/store/apps/details?id=com.app.lordicl';

    /** The minimum in force, or null when the gate is off. */
    public static function minimum(): ?string
    {
        $v = Cache::remember('app-min-version', 60, fn () => (string) (Setting::where('group', self::GROUP)->where('key', self::KEY)->value('value') ?? ''));

        return preg_match('/^\d+(\.\d+){1,3}$/', $v) ? $v : null;
    }

    public static function setMinimum(?string $version): void
    {
        $version = trim((string) $version);
        abort_if($version !== '' && ! preg_match('/^\d+(\.\d+){1,3}$/', $version), 422, 'Write the version like 3.11.17.');
        Setting::updateOrCreate(['group' => self::GROUP, 'key' => self::KEY], ['value' => $version, 'type' => 'string']);
        Cache::forget('app-min-version');
    }

    public function handle(Request $request, Closure $next): Response
    {
        $min = self::minimum();
        if ($min === null || ! $this->isAppTraffic($request)) {
            return $next($request);
        }
        $sent = trim((string) $request->header('X-App-Version'));
        if ($sent !== '' && preg_match('/^\d+(\.\d+){1,3}$/', $sent) && version_compare($sent, $min, '>=')) {
            return $next($request);
        }

        return response()->json([
            'message' => self::MESSAGE,
            'update_required' => true,
            'min_version' => $min,
            'store_url' => self::STORE_URL,
        ], 401);
    }

    protected function isAppTraffic(Request $request): bool
    {
        if (! $request->is('api/v1/*')) {
            return false;   // the L-BOX device API and everything else
        }

        return filled($request->bearerToken())
            || $request->is('api/v1/auth/*', 'api/v1/phone/missed-call/*');
    }
}
