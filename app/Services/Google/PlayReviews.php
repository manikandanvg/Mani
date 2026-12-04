<?php

namespace App\Services\Google;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Google Play Developer API — reviews of the published app (board 2026-10-31 item 14:
 * "how to integrate the Play review" → testimonials are pulled from the store).
 *
 * How it works (no Google SDK needed):
 *   1. A Google Cloud SERVICE ACCOUNT is created and invited in Play Console →
 *      Users & permissions with "View app information" + "Reply to reviews".
 *   2. Its JSON key file path goes to GOOGLE_PLAY_SERVICE_ACCOUNT_JSON (.env); the
 *      app's package name to GOOGLE_PLAY_PACKAGE (com.app.lordicl).
 *   3. This class signs a JWT (RS256) with the key, exchanges it for an OAuth token
 *      (scope androidpublisher) and calls reviews.list.
 *
 * Limits set by Google: the API returns only reviews written or edited in the LAST
 * SEVEN DAYS (older ones are available as a CSV export in Play Console), so the import
 * is scheduled daily and keeps what it has already fetched.
 */
class PlayReviews
{
    /** Where a key uploaded from the admin page (Website → Testimonials) is kept — never public. */
    public static function uploadedKeyPath(): string
    {
        return (string) (config('services.google_play.uploaded_key_path') ?: storage_path('app/private/google/play-service-account.json'));
    }

    /** The service-account key in use: the .env path when set, else the one uploaded in admin. */
    public static function keyPath(): ?string
    {
        $env = (string) config('services.google_play.service_account_json');
        if ($env !== '' && is_file($env)) {
            return $env;
        }

        return is_file(self::uploadedKeyPath()) ? self::uploadedKeyPath() : null;
    }

    /** The key's account e-mail — what has to be invited in Play Console. Null when no key. */
    public static function keyAccount(): ?string
    {
        $path = self::keyPath();
        $sa = $path ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($sa) ? ($sa['client_email'] ?? null) : null;
    }

    /** Keep a key uploaded from the admin page. Returns the account e-mail in it. */
    public static function saveKey(string $json): string
    {
        $sa = json_decode($json, true);
        abort_unless(is_array($sa) && ! empty($sa['client_email']) && ! empty($sa['private_key']), 422,
            'This is not a Google service-account key file (.json with client_email and private_key).');
        $path = self::uploadedKeyPath();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $json);
        @chmod($path, 0600);
        Cache::forget('google-play-token');

        return (string) $sa['client_email'];
    }

    public function configured(): bool
    {
        return filled(config('services.google_play.package')) && self::keyPath() !== null;
    }

    /**
     * Write reviews into Testimonials (new ones unpublished unless $publish). A review already
     * imported is updated, never doubled, and keeps its published state.
     *
     * @param  array<int, array{id:string, author:string, rating:int, text:string, device:?string, at:\Illuminate\Support\Carbon}>  $reviews
     * @return array{fetched:int, new:int, updated:int, skipped:int}
     */
    public function import(array $reviews, int $minRating = 4, bool $publish = false): array
    {
        [$new, $updated, $skipped] = [0, 0, 0];
        foreach ($reviews as $r) {
            if ($r['rating'] < $minRating || $r['text'] === '' || $r['id'] === '') {
                $skipped++;

                continue;
            }
            $t = \App\Models\Testimonial::firstOrNew(['source' => 'google_play', 'source_ref' => $r['id']]);
            $isNew = ! $t->exists;
            $t->fill([
                // a monthly report has no reviewer names: keep the name Google gave earlier
                'name' => ! $isNew && $r['author'] === 'Play Store user' ? $t->name : mb_substr($r['author'], 0, 150),
                'location' => 'Google Play' . (! empty($r['device']) ? ' · ' . mb_substr((string) $r['device'], 0, 120) : ''),
                'rating' => max(1, min(5, $r['rating'])),
                'body' => ['en' => $r['text']] + (array) ($t->body ?? []),
                'is_published' => $isNew ? $publish : (bool) $t->is_published,
                'sort' => $t->sort ?: 100,
            ]);
            if (! $t->created_at) {
                $t->created_at = $r['at'];
            }
            $t->save();
            $isNew ? $new++ : $updated++;
        }

        return ['fetched' => count($reviews), 'new' => $new, 'updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Reviews from the file Play Console gives (Download reports → Reviews, a .csv per month).
     * That file holds EVERY review of the month — the API only serves the last seven days — but
     * not the reviewer's name, so those come in as "Play Store user".
     *
     * @return array<int, array{id:string, author:string, rating:int, text:string, device:?string, at:\Illuminate\Support\Carbon}>
     */
    public static function parseCsv(string $contents): array
    {
        // Play Console writes UTF-16 with a byte-order mark; accept UTF-8 too.
        if (str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF")) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'UTF-16');
        }
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, (string) $contents);
        rewind($handle);
        $head = array_map(fn ($h) => strtolower(trim((string) $h)), (array) fgetcsv($handle));
        $col = fn (string $name) => array_search($name, $head, true);
        [$cRating, $cText, $cTitle, $cLink, $cDevice, $cMillis, $cDate] = [
            $col('star rating'), $col('review text'), $col('review title'), $col('review link'), $col('device'),
            $col('review last update millis since epoch'), $col('review submit date and time'),
        ];
        abort_if($cRating === false || $cText === false, 422,
            'This is not a Play Console reviews file — it needs the columns "Star Rating" and "Review Text".');

        $out = [];
        while (($row = fgetcsv($handle)) !== false) {
            $text = trim((string) ($row[$cText] ?? ''));
            $title = $cTitle !== false ? trim((string) ($row[$cTitle] ?? '')) : '';
            $link = $cLink !== false ? (string) ($row[$cLink] ?? '') : '';
            preg_match('/reviewId=([^&\s]+)/', $link, $m);
            $at = $cMillis !== false && is_numeric($row[$cMillis] ?? null)
                ? \Illuminate\Support\Carbon::createFromTimestampMs((int) $row[$cMillis])
                : ($cDate !== false && filled($row[$cDate] ?? null) ? \Illuminate\Support\Carbon::parse($row[$cDate]) : now());
            $out[] = [
                // a row without a link still imports once: its text and date name it
                'id' => $m[1] ?? ('csv-' . md5($text . '|' . $at->timestamp)),
                'author' => 'Play Store user',
                'rating' => (int) ($row[$cRating] ?? 0),
                'text' => $text !== '' ? $text : $title,
                'device' => $cDevice !== false ? (trim((string) ($row[$cDevice] ?? '')) ?: null) : null,
                'at' => $at,
            ];
        }
        fclose($handle);

        return $out;
    }

    /**
     * @return array<int, array{id:string, author:string, rating:int, text:string, language:?string, device:?string, at:\Illuminate\Support\Carbon}>
     */
    public function fetch(int $max = 200): array
    {
        $package = (string) config('services.google_play.package');
        $out = [];
        $token = null;
        do {
            $res = Http::withOptions(['verify' => app_ca()])->withToken($this->accessToken())
                ->get("https://androidpublisher.googleapis.com/androidpublisher/v3/applications/{$package}/reviews", array_filter([
                    'maxResults' => 100,
                    'token' => $token,
                    'translationLanguage' => 'en',
                ]))->throw()->json();
            foreach ($res['reviews'] ?? [] as $r) {
                $c = $r['comments'][0]['userComment'] ?? [];
                $out[] = [
                    'id' => (string) ($r['reviewId'] ?? ''),
                    'author' => (string) ($r['authorName'] ?? 'Play Store user'),
                    'rating' => (int) ($c['starRating'] ?? 0),
                    'text' => trim((string) ($c['text'] ?? '')),
                    'language' => $c['reviewerLanguage'] ?? null,
                    'device' => $c['deviceMetadata']['productName'] ?? null,
                    'at' => \Illuminate\Support\Carbon::createFromTimestamp((int) ($c['lastModified']['seconds'] ?? time())),
                    // our own answer on the Play Store, when there is one
                    'reply' => trim((string) (collect($r['comments'] ?? [])->pluck('developerComment.text')->filter()->first() ?? '')) ?: null,
                ];
            }
            $token = $res['tokenPagination']['nextPageToken'] ?? null;
        } while ($token && count($out) < $max);

        return $out;
    }

    /** Google's limit for a reply on the Play Store. */
    public const REPLY_MAX = 350;

    /**
     * Reviews of the last 7 days (every rating) that nobody has answered yet — the cards on
     * admin → Website → Testimonials (board 2026-12-04). One we have just answered is left out
     * at once, even while Google still lists it as open.
     *
     * @return array<int, array{id:string, author:string, rating:int, text:string, device:?string, date:string}>
     */
    public function unreplied(): array
    {
        $answered = (array) Cache::get('google-play-replied', []);

        return collect($this->fetch())
            ->filter(fn ($r) => $r['id'] !== '' && $r['reply'] === null && ! in_array($r['id'], $answered, true))
            ->sortByDesc(fn ($r) => $r['at']->timestamp)
            ->map(fn ($r) => ['id' => $r['id'], 'author' => $r['author'], 'rating' => $r['rating'], 'text' => $r['text'],
                'device' => $r['device'], 'date' => $r['at']->timezone(config('app.timezone'))->format('d M Y, h:i A')])
            ->values()->all();
    }

    /** Publish our answer under a review on the Play Store (it replaces an earlier answer). */
    public function reply(string $reviewId, string $text): void
    {
        $text = trim($text);
        abort_if($text === '', 422, 'Write the reply first.');
        abort_if(mb_strlen($text) > self::REPLY_MAX, 422, 'A Play Store reply can have at most ' . self::REPLY_MAX . ' characters.');
        $package = (string) config('services.google_play.package');

        Http::withOptions(['verify' => app_ca()])->withToken($this->accessToken())
            ->post("https://androidpublisher.googleapis.com/androidpublisher/v3/applications/{$package}/reviews/" . rawurlencode($reviewId) . ':reply',
                ['replyText' => $text])->throw();

        Cache::put('google-play-replied', array_values(array_unique([...(array) Cache::get('google-play-replied', []), $reviewId])), now()->addDays(8));
    }

    /** Google's own sentence when it refuses a call (Laravel's exception text cuts it short). */
    public static function said(\Throwable $e): string
    {
        return $e instanceof \Illuminate\Http\Client\RequestException
            ? (string) ($e->response->json('error.message') ?? $e->response->json('error_description') ?? $e->getMessage())
            : $e->getMessage();
    }

    /**
     * EVERY review the app ever got (board 2026-12-04): Play Console keeps a reviews file per month
     * in a Google Cloud Storage folder (Download reports → Reviews → "Copy Cloud Storage URI",
     * gs://pubsite_prod_…/reviews/). The key's account reads them when it is invited in Play
     * Console with "View app information and download bulk reports". No reviewer names in these.
     *
     * @param  int|null  $months  only the newest N monthly files (null = all)
     * @return array{files:int, reviews:array<int, array{id:string, author:string, rating:int, text:string, device:?string, at:\Illuminate\Support\Carbon}>}
     */
    public function fetchReports(?int $months = null): array
    {
        $bucket = (string) config('services.google_play.reports_bucket');
        abort_if($bucket === '', 422, 'The Play Console reports folder is not set (GOOGLE_PLAY_REPORTS_BUCKET).');
        $package = (string) config('services.google_play.package');
        $http = fn () => Http::withOptions(['verify' => app_ca()])->timeout(60)
            ->withToken($this->accessToken('https://www.googleapis.com/auth/devstorage.read_only'));

        [$names, $page] = [[], null];
        do {
            $res = $http()->get("https://storage.googleapis.com/storage/v1/b/{$bucket}/o", array_filter([
                'prefix' => "reviews/reviews_{$package}_", 'fields' => 'items(name),nextPageToken', 'pageToken' => $page,
            ]))->throw()->json();
            foreach ($res['items'] ?? [] as $item) {
                if (str_ends_with((string) $item['name'], '.csv')) {
                    $names[] = (string) $item['name'];
                }
            }
            $page = $res['nextPageToken'] ?? null;
        } while ($page);

        rsort($names);   // …_202612.csv first
        if ($months !== null) {
            $names = array_slice($names, 0, max(1, $months));
        }

        $reviews = [];
        foreach ($names as $name) {
            $csv = $http()->get("https://storage.googleapis.com/storage/v1/b/{$bucket}/o/" . rawurlencode($name), ['alt' => 'media'])->throw()->body();
            array_push($reviews, ...self::parseCsv($csv));
        }

        return ['files' => count($names), 'reviews' => $reviews];
    }

    /** OAuth2 access token for the service account (cached for 50 minutes). */
    public function accessToken(string $scope = 'https://www.googleapis.com/auth/androidpublisher'): string
    {
        $cacheKey = $scope === 'https://www.googleapis.com/auth/androidpublisher' ? 'google-play-token' : 'google-play-token:' . md5($scope);

        return Cache::remember($cacheKey, 3000, function () use ($scope) {
            $sa = json_decode((string) file_get_contents((string) self::keyPath()), true);
            abort_unless(is_array($sa) && ! empty($sa['client_email']) && ! empty($sa['private_key']), 500, 'Service-account JSON is not valid.');

            $now = time();
            $segments = [
                $this->b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
                $this->b64(json_encode([
                    'iss' => $sa['client_email'],
                    'scope' => $scope,
                    'aud' => 'https://oauth2.googleapis.com/token',
                    'iat' => $now,
                    'exp' => $now + 3600,
                ])),
            ];
            $signature = '';
            openssl_sign(implode('.', $segments), $signature, $sa['private_key'], OPENSSL_ALGO_SHA256);
            $jwt = implode('.', $segments) . '.' . $this->b64($signature);

            $res = Http::withOptions(['verify' => app_ca()])->asForm()->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])->throw()->json();

            return (string) $res['access_token'];
        });
    }

    protected function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
