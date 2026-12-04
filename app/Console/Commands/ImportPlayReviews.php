<?php

namespace App\Console\Commands;

use App\Services\Google\PlayReviews;
use Illuminate\Console\Command;

/**
 * Board 2026-10-31 (item 14): Play Store reviews → Website → Testimonials.
 *
 *   php artisan testimonials:import-play-reviews               # 4★ and 5★ reviews with text, unpublished
 *   php artisan testimonials:import-play-reviews --publish     # …and publish them straight away
 *   php artisan testimonials:import-play-reviews --min-rating=3
 *
 * Scheduled daily (routes/console.php) once GOOGLE_PLAY_PACKAGE and
 * GOOGLE_PLAY_SERVICE_ACCOUNT_JSON are set; Google only serves the last 7 days of reviews.
 */
class ImportPlayReviews extends Command
{
    protected $signature = 'testimonials:import-play-reviews
        {--min-rating=4 : Lowest star rating to import}
        {--publish : Publish imported reviews immediately (default: unpublished, for HQ review)}
        {--history : Read the monthly report files Play Console keeps (every review, not only the last 7 days)}
        {--months= : With --history: only the newest N monthly files}';

    protected $description = 'Import Google Play reviews of the app as testimonials';

    public function handle(PlayReviews $play): int
    {
        if (! $play->configured()) {
            $this->warn('Google Play is not configured: upload the key on admin → Website → Testimonials → "Play Store key", or set GOOGLE_PLAY_SERVICE_ACCOUNT_JSON (path to the service-account key) in .env.');

            return self::SUCCESS;   // scheduled run must not fail while unconfigured
        }

        try {
            if ($this->option('history')) {
                // the monthly files Play Console keeps: the whole history, or the newest N months
                $got = $play->fetchReports($this->option('months') !== null ? (int) $this->option('months') : null);
                $this->line("Monthly report files read: {$got['files']}");
                $reviews = $got['reviews'];
            } else {
                $reviews = $play->fetch();
            }
        } catch (\Throwable $e) {
            $this->error('Play API error: ' . $e->getMessage());

            return self::FAILURE;
        }

        $min = (int) $this->option('min-rating');
        $r = $play->import($reviews, $min, (bool) $this->option('publish'));

        $this->info("Play reviews fetched: {$r['fetched']} · new: {$r['new']} · updated: {$r['updated']} · skipped (below {$min}★ / empty): {$r['skipped']}");

        return self::SUCCESS;
    }
}
