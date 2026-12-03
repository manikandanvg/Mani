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
            ->callAction('importCsv', data: ['file' => $file, 'min_rating' => 4, 'publish' => false])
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
            ->callAction('importCsv', data: ['file' => UploadedFile::fake()->createWithContent('again.csv', $this->csv()), 'min_rating' => 4, 'publish' => false]);
        $this->assertSame(2, Testimonial::where('source', 'google_play')->count());
        $this->assertTrue($first->fresh()->is_published);
    }

    public function test_a_file_that_is_not_a_reviews_export_is_refused(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        PlayReviews::parseCsv("Name,Amount\nA,1\n");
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
