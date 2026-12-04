<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The app's Info screen shows the published testimonials — Play Store reviews first. */
class TestimonialsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_published_testimonials_are_served_longest_text_first_up_to_sixty(): void
    {
        $row = fn (string $name, string $text, int $rating, bool $published, ?string $source = null) => DB::table('testimonials')->insert([
            'name' => $name, 'body' => json_encode(['en' => $text]), 'rating' => $rating,
            'is_published' => $published, 'source' => $source, 'source_ref' => $source ? 'r-' . $name : null,
            'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row('Short', 'Good', 5, true);
        $row('Long', 'I have been saving with them for two years and the branch staff explain everything patiently.', 4, true, 'google_play');
        $row('Medium', 'Very useful app for gold saving', 5, true);
        $row('Hidden', str_repeat('Unpublished review. ', 20), 5, false, 'google_play');
        $row('Empty', '', 5, true);

        $res = $this->getJson('/api/v1/testimonials')->assertOk();
        // the longest review leads the carousel; unpublished and empty ones are left out
        $this->assertSame(['Long', 'Medium', 'Short'], collect($res->json('data'))->pluck('name')->all());
        $this->assertTrue($res->json('data.0.from_play_store'));
        $this->assertEquals(4.7, $res->json('average'));
        $this->assertSame(3, $res->json('total'));

        // never more than sixty, and the average still speaks for all of them
        foreach (range(1, 70) as $i) {
            $row('Bulk ' . $i, 'Nice service number ' . $i, 5, true);
        }
        $res = $this->getJson('/api/v1/testimonials')->assertOk();
        $this->assertCount(60, $res->json('data'));
        $this->assertSame('Long', $res->json('data.0.name'));
        $this->assertSame(73, $res->json('total'));
    }
}
