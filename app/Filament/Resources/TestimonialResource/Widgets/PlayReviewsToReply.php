<?php

namespace App\Filament\Resources\TestimonialResource\Widgets;

use App\Services\Google\PlayReviews;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

/**
 * Board 2026-12-04 — admin → Website → Testimonials: a card for every Play Store review of the
 * last 7 days (any rating) that has no reply yet, with the reply written and sent right here.
 * Google lists only the last 7 days; an older review is answered from its row in the table.
 */
class PlayReviewsToReply extends Widget
{
    protected static string $view = 'filament.widgets.play-reviews-to-reply';

    protected int|string|array $columnSpan = 'full';

    /** @var array<int, array{id:string, author:string, rating:int, text:string, device:?string, date:string}> */
    public array $reviews = [];

    /** Reply being typed, by card position. */
    public array $replies = [];

    public ?string $problem = null;

    public static function canView(): bool
    {
        return app(PlayReviews::class)->configured();
    }

    public function mount(): void
    {
        $this->load();
    }

    public function load(): void
    {
        $this->problem = null;
        $this->replies = [];
        try {
            $this->reviews = app(PlayReviews::class)->unreplied();
        } catch (\Throwable $e) {
            $this->reviews = [];
            $this->problem = mb_substr(PlayReviews::said($e), 0, 300);
        }
    }

    public function send(int $i): void
    {
        $review = $this->reviews[$i] ?? null;
        if (! $review) {
            return;
        }
        try {
            app(PlayReviews::class)->reply($review['id'], (string) ($this->replies[$i] ?? ''));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            Notification::make()->warning()->title($e->getMessage())->send();

            return;
        } catch (\Throwable $e) {
            Notification::make()->danger()->title('Google refused the reply')->body(mb_substr(PlayReviews::said($e), 0, 400))->persistent()->send();

            return;
        }

        Notification::make()->success()->title('Reply published on the Play Store')->body('To ' . $review['author'])->send();
        unset($this->reviews[$i], $this->replies[$i]);
        $this->reviews = array_values($this->reviews);
        $this->replies = [];
    }
}
