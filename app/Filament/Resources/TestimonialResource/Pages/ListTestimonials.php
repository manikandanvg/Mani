<?php

namespace App\Filament\Resources\TestimonialResource\Pages;

use App\Filament\Resources\TestimonialResource;
use App\Services\Google\PlayReviews;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

/**
 * Website → Testimonials. Board 2026-12-03: Play Store reviews are imported from here —
 *
 *   · "Import from Play Store"   asks Google directly (needs the key; last 7 days only);
 *   · "Import Play Console file" reads the monthly reviews .csv downloaded from Play Console
 *                                (every review, no key needed, no reviewer names);
 *   · "Play Store key"           uploads the Google service-account key the first one uses.
 *
 * Imported reviews arrive unpublished unless told otherwise; the app and the website show only
 * published ones.
 */
class ListTestimonials extends ListRecords
{
    protected static string $resource = TestimonialResource::class;

    /** Board 2026-12-04: cards for the Play Store reviews that still have no reply. */
    protected function getHeaderWidgets(): array
    {
        return [\App\Filament\Resources\TestimonialResource\Widgets\PlayReviewsToReply::class];
    }

    /** Lowest rating + publish switch, shared by both imports. */
    protected function importOptions(): array
    {
        return [
            Forms\Components\Select::make('min_rating')->label('Lowest rating to import')
                ->options([5 => '5 ★ only', 4 => '4 ★ and above', 3 => '3 ★ and above', 1 => 'All ratings'])
                ->default(4)->required()->native(false),
            Forms\Components\Toggle::make('publish')->label('Publish them straight away')->default(false),
        ];
    }

    protected function report(array $r, int $min, bool $fromGoogle = false): void
    {
        // nothing came back from Google: say why, so it does not read as a failure
        if ($fromGoogle && $r['fetched'] === 0) {
            Notification::make()->info()
                ->title('No new reviews in the last 7 days')
                ->body('The key works. Google only gives reviews written or edited in the last 7 days. For older reviews, download the reviews file from Play Console and use "Import Play Console file".')
                ->persistent()->send();

            return;
        }
        Notification::make()->success()
            ->title("Imported: {$r['new']} new · {$r['updated']} updated")
            ->body("{$r['fetched']} review(s) read · {$r['skipped']} left out (below {$min} ★ or without text).")
            ->persistent()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('importPlay')->label('Import from Play Store')->icon('heroicon-o-arrow-down-tray')->color('success')
                ->modalHeading('Import from Play Store')->modalWidth('md')->modalSubmitActionLabel('Import')
                ->form(fn () => app(PlayReviews::class)->configured()
                    ? $this->importOptions()
                    : [Forms\Components\Placeholder::make('need_key')->label('')
                        ->content('No Play Store key is on file yet. Upload it with the "Play Store key" button first, or use "Import Play Console file".')])
                ->action(function (array $data) {
                    $play = app(PlayReviews::class);
                    if (! $play->configured()) {
                        Notification::make()->warning()->title('Upload the Play Store key first')->send();

                        return;
                    }
                    try {
                        $r = $play->import($play->fetch(), (int) $data['min_rating'], (bool) ($data['publish'] ?? false));
                    } catch (\Throwable $e) {
                        // Google's own sentence in full (Laravel's exception text cuts it short), then
                        // the one thing that is missing.
                        $said = $e instanceof \Illuminate\Http\Client\RequestException
                            ? (string) ($e->response->json('error.message') ?? $e->response->json('error_description') ?? $e->getMessage())
                            : $e->getMessage();
                        $account = PlayReviews::keyAccount() ?: 'the key\'s account';
                        $hint = match (true) {
                            (bool) preg_match('/has not been used in project|is disabled/i', $said) => 'Open the link above with the Google account that owns that project, click Enable, wait a few minutes and import again.',
                            (bool) preg_match('/caller does not have permission|insufficient permissions/i', $said) => 'Invite ' . $account . ' in Play Console → Users and permissions with access to reviews (a new invitation can take up to a day).',
                            (bool) preg_match('/invalid_grant|invalid jwt|account not found/i', $said) => 'The key is no longer valid — create a new key for ' . $account . ' and upload it with "Play Store key".',
                            default => 'Check that the Google Play Android Developer API is enabled and that ' . $account . ' is invited in Play Console with access to reviews.',
                        };
                        Notification::make()->danger()->title('Google refused the request')
                            ->body(mb_substr($said, 0, 600) . ' — ' . $hint)
                            ->persistent()->send();

                        return;
                    }
                    $this->report($r, (int) $data['min_rating'], fromGoogle: true);
                }),

            // Board 2026-12-04: the whole review history, from the monthly files Play Console keeps.
            Actions\Action::make('importHistory')->label('Import all past reviews')->icon('heroicon-o-archive-box-arrow-down')->color('success')
                ->modalHeading('Import all past reviews')->modalWidth('md')->modalSubmitActionLabel('Import')
                ->visible(fn () => app(PlayReviews::class)->configured())
                ->form(fn () => $this->importOptions())
                ->action(function (array $data) {
                    $play = app(PlayReviews::class);
                    try {
                        $got = $play->fetchReports();
                        $r = $play->import($got['reviews'], (int) $data['min_rating'], (bool) ($data['publish'] ?? false));
                    } catch (\Throwable $e) {
                        $said = $e instanceof \Illuminate\Http\Client\RequestException
                            ? (string) ($e->response->json('error.message') ?? $e->getMessage())
                            : $e->getMessage();
                        Notification::make()->danger()->title('Google refused the request')
                            ->body(mb_substr($said, 0, 500) . ' — In Play Console → Users and permissions, give ' . (PlayReviews::keyAccount() ?: 'the key\'s account')
                                . ' the permission "View app information and download bulk reports" (account level). A new permission can take up to a day.')
                            ->persistent()->send();

                        return;
                    }
                    if ($got['files'] === 0) {
                        Notification::make()->info()->title('No review files yet')
                            ->body('Play Console has not written a monthly reviews file for this app.')->persistent()->send();

                        return;
                    }
                    Notification::make()->success()
                        ->title("Imported: {$r['new']} new · {$r['updated']} updated")
                        ->body("{$got['files']} monthly file(s) · {$r['fetched']} review(s) read · {$r['skipped']} left out (below {$data['min_rating']} ★ or without text).")
                        ->persistent()->send();
                }),

            Actions\Action::make('importCsv')->label('Import Play Console file')->icon('heroicon-o-document-arrow-up')->color('gray')
                ->modalHeading('Import Play Console file')->modalWidth('md')->modalSubmitActionLabel('Import')
                ->form(fn () => array_merge([
                    // several months at once (board 2026-12-04): one file per month from Play Console
                    Forms\Components\FileUpload::make('file')->label('Reviews files (.csv) from Play Console')
                        ->multiple()->maxFiles(36)->storeFiles(false)->required()->maxSize(20480)
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel', 'application/octet-stream', 'application/csv']),
                ], $this->importOptions()))
                ->action(function (array $data) {
                    try {
                        $reviews = [];
                        foreach (\Illuminate\Support\Arr::wrap($data['file']) as $file) {
                            array_push($reviews, ...PlayReviews::parseCsv((string) file_get_contents($file->getRealPath())));
                        }
                        $r = app(PlayReviews::class)->import($reviews, (int) $data['min_rating'], (bool) ($data['publish'] ?? false));
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                        Notification::make()->danger()->title('Could not read the file')->body($e->getMessage())->persistent()->send();

                        return;
                    }
                    $this->report($r, (int) $data['min_rating']);
                }),

            Actions\Action::make('playKey')->label('Play Store key')->icon('heroicon-o-key')->color('gray')
                ->modalHeading('Play Store key')->modalWidth('md')->modalSubmitActionLabel('Save key')
                ->form([
                    Forms\Components\Placeholder::make('current')->label('Key on file')
                        ->content(fn () => PlayReviews::keyAccount() ?: 'None'),
                    Forms\Components\FileUpload::make('key')->label('Google service-account key (.json)')
                        ->storeFiles(false)->required()->maxSize(64)
                        ->acceptedFileTypes(['application/json', 'text/plain', 'application/octet-stream']),
                ])
                ->action(function (array $data) {
                    $file = is_array($data['key']) ? reset($data['key']) : $data['key'];
                    try {
                        $account = PlayReviews::saveKey((string) file_get_contents($file->getRealPath()));
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                        Notification::make()->danger()->title('Key not saved')->body($e->getMessage())->persistent()->send();

                        return;
                    }
                    Notification::make()->success()->title('Key saved')
                        ->body('Invite ' . $account . ' in Play Console → Users and permissions, with access to reviews.')
                        ->persistent()->send();
                }),

            Actions\CreateAction::make(),
        ];
    }
}
