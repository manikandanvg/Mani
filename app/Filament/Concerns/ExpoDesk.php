<?php

namespace App\Filament\Concerns;

use App\Models\Expo;
use Filament\Notifications\Notification;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** The Head Office desks at an expo (attendance, checkout): which expo, and a refusal shown as a notification. */
trait ExpoDesk
{
    /** [id => label], newest first, cancelled ones left out. */
    protected function expoOptions(): array
    {
        return Expo::where('status', '!=', 'cancelled')->latest('starts_at')->get()
            ->mapWithKeys(fn (Expo $e) => [$e->id => $e->expo_no . ' — ' . $e->name . ' (' . $e->starts_at->format('d M Y') . ')'])->all();
    }

    /** The expo running today, else the next one, else the last one. */
    protected function currentExpoId(): ?int
    {
        $open = Expo::where('status', '!=', 'cancelled');

        return (clone $open)->where('ends_at', '>=', now()->startOfDay())->orderBy('starts_at')->value('id') ?? (clone $open)->latest('starts_at')->value('id');
    }

    protected function attempt(\Closure $do): mixed
    {
        try {
            return $do();
        } catch (HttpException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            return null;
        }
    }
}
