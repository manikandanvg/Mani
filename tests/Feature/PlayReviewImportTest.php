<?php

namespace Tests\Feature;

use App\Filament\Resources\TestimonialResource\Pages\ListTestimonials;
use App\Models\Testimonial;
use App\Models\User;
use App\Services\Google\PlayReviews;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Board 2026-12-03: Play Store reviews are imported from admin → Website → Testimonials —
 * straight from Google (with the key) or from the reviews file Play Console gives.
 */
class PlayReviewImportTest extends TestCase
{
    use RefreshDatabase;

    protected string $keyPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('email', 'admin@lordicl.com')->firstOrFail());
        $this->keyPath = sys_get_temp_dir() . '/play-key-test-' . uniqid() . '.json';
        config(['services.google_play.package' => 'com.app.lordicl', 'services.google_play.service_account_json' => null,
            'services.google_play.uploaded_key_path' => $this->keyPath]);
        Cache::forget('google-play-token');
    }

    protected function tearDown(): void
    {
        @unlink($this->keyPath);
        parent::tearDown();
    }

    protected function csv(): string
    {
        $rows = [
            ['Package Name', 'Device', 'Review Submit Date and Time', 'Review Last Update Millis Since Epoch', 'Star Rating', 'Review Title', 'Review Text', 'Review Link'],
            ['com.app.lordicl', 'redmi', '2026-11-20T10:00:00Z', '1795168800000', '5', '', 'Very useful app for gold saving', 'https://play.google.com/apps/publish?account=1#ReviewDetailsPlace:p=com.app.lordicl&reviewId=gp:AAA111'],
            ['com.app.lordicl', 'vivo', '2026-11-21T10:00:00Z', '1795255200000', '2', '', 'Slow', 'https://play.google.com/x?reviewId=gp:BBB222'],
            ['com.app.lordicl', 'oppo', '2026-11-22T10:00:00Z', '1795341600000', '4', 'Good', '', 'https://play.google.com/x?reviewId=gp:CCC333'],
            ['com.app.lordicl', 'oppo', '2026-11-23T10:00:00Z', '1795428000000', '5', '', '', 'https://play.google.com/x?reviewId=gp:DDD444'],
        ];
        $out = fopen('php://temp', 'r+');
        foreach ($rows as $r) {
            fputcsv($out, $r);
        }
        rewind($out);

        // Play Console writes UTF-16 with a byte-order mark
        return "\xFF\xFE" . mb_convert_encoding(stream_get_contents($out), 'UTF-16LE', 'UTF-8');
    }

    public function test_play_console_file_is_imported_once_and_arrives_unpublished(): void
    {
        $file = UploadedFile::fake()->createWithContent('reviews_com.app.lordicl_202611.csv', $this->csv());

        Livewire::test(ListTestimonials::class)
            ->callAction('importCsv', data: ['file' => [$file], 'min_rating' => 4, 'publish' => false])
            ->assertHasNoActionErrors();

        // 5★ with text and 4★ with only a title come in; 2★ and the empty 5★ are left out
        $this->assertSame(['gp:AAA111', 'gp:CCC333'], Testimonial::where('source', 'google_play')->orderBy('source_ref')->pluck('source_ref')->all());
        $first = Testimonial::where('source_ref', 'gp:AAA111')->first();
        $this->assertSame('Very useful app for gold saving', $first->body['en']);
        $this->assertSame(5, (int) $first->rating);
        $this->assertFalse($first->is_published);
        $this->assertSame('Good', Testimonial::where('source_ref', 'gp:CCC333')->first()->body['en']);

        // published by Head Office, then the same file again: nothing doubles, nothing is unpublished
        $first->update(['is_published' => true]);
        Livewire::test(ListTestimonials::class)
            ->callAction('importCsv', data: ['file' => [UploadedFile::fake()->createWithContent('again.csv', $this->csv()), UploadedFile::fake()->createWithContent('again2.csv', $this->csv())], 'min_rating' => 4, 'publish' => false]);
        $this->assertSame(2, Testimonial::where('source', 'google_play')->count());
        $this->assertTrue($first->fresh()->is_published);
    }

    public function test_a_file_that_is_not_a_reviews_export_is_refused(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        PlayReviews::parseCsv("Name,Amount\nA,1\n");
    }

    public function test_all_past_reviews_come_from_the_monthly_files_play_console_keeps(): void
    {
        file_put_contents($this->keyPath, json_encode(['client_email' => 'firebase-adminsdk@lord.iam.gserviceaccount.com', 'private_key' => 'not-a-real-key']));
        config(['services.google_play.reports_bucket' => 'pubsite_prod_1']);
        Cache::put('google-play-token:' . md5('https://www.googleapis.com/auth/devstorage.read_only'), 'tok', 600);
        // Google gave this reviewer's name earlier; the monthly file has no names
        Testimonial::forceCreate(['name' => 'Kumar', 'body' => ['en' => 'old text'], 'rating' => 5, 'is_published' => true,
            'source' => 'google_play', 'source_ref' => 'gp:AAA111', 'sort' => 100]);

        Http::fake([
            'storage.googleapis.com/storage/v1/b/pubsite_prod_1/o?*' => Http::response(['items' => [
                ['name' => 'reviews/reviews_com.app.lordicl_202610.csv'],
                ['name' => 'reviews/reviews_com.app.lordicl_202611.csv'],
            ]]),
            'storage.googleapis.com/storage/v1/b/pubsite_prod_1/o/*' => Http::response($this->csv()),
        ]);

        Livewire::test(ListTestimonials::class)
            ->callAction('importHistory', data: ['min_rating' => 4, 'publish' => true])
            ->assertHasNoActionErrors();

        Http::assertSent(fn ($req) => str_contains($req->url(), 'prefix=reviews%2Freviews_com.app.lordicl_'));
        // two files with the same reviews: each review once, with its own review date
        $this->assertSame(2, Testimonial::where('source', 'google_play')->count());
        $kumar = Testimonial::where('source_ref', 'gp:AAA111')->first();
        $this->assertSame('Kumar', $kumar->name);
        $this->assertSame('Very useful app for gold saving', $kumar->body['en']);
        $new = Testimonial::where('source_ref', 'gp:CCC333')->first();
        $this->assertTrue($new->is_published);
        $this->assertSame('2026-11-22', $new->created_at->utc()->toDateString());

        $this->artisan('testimonials:import-play-reviews --history --months=1')
            ->expectsOutputToContain('Monthly report files read: 1')->assertSuccessful();
        $this->assertSame(2, Testimonial::where('source', 'google_play')->count());
    }

    public function test_reviews_without_a_reply_show_as_cards_and_are_answered_from_admin(): void
    {
        file_put_contents($this->keyPath, json_encode(['client_email' => 'firebase-adminsdk@lord.iam.gserviceaccount.com', 'private_key' => 'not-a-real-key']));
        Cache::put('google-play-token', 'tok', 600);
        Cache::forget('google-play-replied');
        $user = fn (int $stars, string $text) => ['userComment' => ['starRating' => $stars, 'text' => $text, 'lastModified' => ['seconds' => time()]]];
        Http::fake([
            'androidpublisher.googleapis.com/*:reply' => Http::response(['result' => ['replyText' => 'x']]),
            'androidpublisher.googleapis.com/*' => Http::response(['reviews' => [
                ['reviewId' => 'gp:OPEN1', 'authorName' => 'Selvi', 'comments' => [$user(2, 'Login is slow')]],
                ['reviewId' => 'gp:DONE1', 'authorName' => 'Arun', 'comments' => [$user(5, 'Super'), ['developerComment' => ['text' => 'Thank you']]]],
                ['reviewId' => 'gp:OPEN2', 'authorName' => 'Mani', 'comments' => [$user(5, 'Good gold saving')]],
            ]]),
        ]);

        $widget = Livewire::test(\App\Filament\Resources\TestimonialResource\Widgets\PlayReviewsToReply::class)
            ->assertSee('Selvi')->assertSee('Login is slow')->assertSee('Mani')->assertDontSee('Arun');
        $at = collect($widget->get('reviews'))->search(fn ($r) => $r['id'] === 'gp:OPEN1');

        // an empty reply is not sent
        $widget->call('send', $at);
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), ':reply'));

        $widget->set("replies.{$at}", 'Sorry for the trouble — please update the app.')->call('send', $at)
            ->assertDontSee('Selvi')->assertSee('Mani');
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/reviews/gp%3AOPEN1:reply')
            && $req['replyText'] === 'Sorry for the trouble — please update the app.');

        // Google may list it as open for a while yet: the card stays away
        Livewire::test(\App\Filament\Resources\TestimonialResource\Widgets\PlayReviewsToReply::class)
            ->assertDontSee('Selvi')->assertSee('Mani');

        // an older, imported review is answered from its row
        $row = Testimonial::forceCreate(['name' => 'Old reviewer', 'body' => ['en' => 'Nice'], 'rating' => 5, 'is_published' => true,
            'source' => 'google_play', 'source_ref' => 'gp:OLD9', 'sort' => 100]);
        Livewire::test(ListTestimonials::class)
            ->callTableAction('reply', $row, data: ['text' => 'Thank you!'])->assertHasNoTableActionErrors();
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/reviews/gp%3AOLD9:reply') && $req['replyText'] === 'Thank you!');
    }

    public function test_key_upload_then_import_straight_from_google(): void
    {
        $this->assertFalse(app(PlayReviews::class)->configured());

        // a file that is not a key is refused
        Livewire::test(ListTestimonials::class)
            ->callAction('playKey', data: ['key' => UploadedFile::fake()->createWithContent('x.json', '{"hello":"world"}')]);
        $this->assertFalse(app(PlayReviews::class)->configured());

        $key = json_encode(['client_email' => 'firebase-adminsdk@lord.iam.gserviceaccount.com', 'private_key' => 'not-a-real-key']);
        Livewire::test(ListTestimonials::class)
            ->callAction('playKey', data: ['key' => UploadedFile::fake()->createWithContent('fcm.json', $key)]);
        $this->assertTrue(app(PlayReviews::class)->configured());
        $this->assertSame('firebase-adminsdk@lord.iam.gserviceaccount.com', PlayReviews::keyAccount());

        Cache::put('google-play-token', 'tok', 600);   // the sign-in with Google itself is not under test
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'androidpublisher.googleapis.com/*' => Http::response(['reviews' => [
                ['reviewId' => 'gp:LIVE1', 'authorName' => 'Kumar', 'comments' => [['userComment' => ['starRating' => 5, 'text' => 'Trusted jeweller', 'lastModified' => ['seconds' => time()]]]]],
                ['reviewId' => 'gp:LIVE2', 'authorName' => 'Ravi', 'comments' => [['userComment' => ['starRating' => 3, 'text' => 'Okay', 'lastModified' => ['seconds' => time()]]]]],
            ]]),
        ]);
        Livewire::test(ListTestimonials::class)
            ->callAction('importPlay', data: ['min_rating' => 4, 'publish' => true])
            ->assertHasNoActionErrors();

        $row = Testimonial::where('source', 'google_play')->sole();
        $this->assertSame('Kumar', $row->name);
        $this->assertTrue($row->is_published);
    }
}
