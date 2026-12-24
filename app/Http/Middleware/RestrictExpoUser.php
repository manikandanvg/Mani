<?php

namespace App\Http\Middleware;

use App\Filament\Pages\ExpoAttendanceRegister;
use App\Filament\Pages\ExpoCheckout;
use App\Filament\Pages\ExpoPasses;
use Closure;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationBuilder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "expo_user" role (user 2026-12-24): expo desk staff open the Expo desks and nothing else.
 * Every other panel screen sends them back to Attendance, the sidebar lists the desks only, and of
 * the PDF streams under /admin only the pass, the checkout receipt and its tax invoice open.
 */
class RestrictExpoUser
{
    /** The screens of the role, in sidebar order. */
    public const PAGES = [ExpoPasses::class, ExpoAttendanceRegister::class, ExpoCheckout::class];

    /** Streams outside the panel (routes/web.php). redemption.pdf itself opens expo invoices only. */
    public const STREAMS = ['expo.pass', 'expo.sale', 'redemption.pdf'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();   // a web route may carry a distributor's app login (Member) instead of staff
        if (! $user instanceof \App\Models\User || ! $user->isExpoUser()) {
            return $next($request);
        }

        $route = (string) $request->route()?->getName();
        if (! str_starts_with($route, 'filament.admin.')) {
            abort_if($request->is('admin', 'admin/*') && ! in_array($route, self::STREAMS, true), 403);

            return $next($request);
        }

        Filament::getCurrentPanel()?->navigation(fn (NavigationBuilder $builder) => $builder
            ->items(collect(self::PAGES)->flatMap(fn (string $page) => $page::getNavigationItems())->all()));
        $open = str_starts_with($route, 'filament.admin.auth.')
            || in_array($route, array_map(fn (string $page) => $page::getRouteName(), self::PAGES), true);

        return $open ? $next($request) : redirect(ExpoAttendanceRegister::getUrl());
    }
}
