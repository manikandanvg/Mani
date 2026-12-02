<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The app's Info screen shows the published testimonials — Play Store reviews first. */
class TestimonialsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_published_testimonials_are_served_play_reviews_first(): void
    {
        $row = fn (string $name, int $rating, bool $published, ?string $source) => DB::table('testimonials')->insert([
            'name' => $name, 'body' => json_encode(['en' => 'Good service from ' . $name]), 'rating' => $rating,
            'is_published' => $published, 'source' => $source, 'source_ref' => $source ? 'r-' . $name : null,
            'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row('Site', 5, true, null);
        $row('Play', 4, true, 'google_play');
        $row('Hidden', 5, false, 'google_play');

        $res = $this->getJson('/api/v1/testimonials')->assertOk();
        $this->assertSame(['Play', 'Site'], collect($res->json('data'))->pluck('name')->all());
        $this->assertTrue($res->json('data.0.from_play_store'));
        $this->assertSame('Good service from Play', $res->json('data.0.text'));
        $this->assertEquals(4.5, $res->json('average'));
    }
}
