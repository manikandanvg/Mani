<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The app's Info screen shows the published testimonials — the most recent first. */
class TestimonialsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_published_testimonials_are_served_most_recent_first_up_to_sixty(): void
    {
        $row = fn (string $name, string $text, int $rating, bool $published, string $date, ?string $source = null) => DB::table('testimonials')->insert([
            'name' => $name, 'body' => json_encode(['en' => $text]), 'rating' => $rating,
            'is_published' => $published, 'source' => $source, 'source_ref' => $source ? 'r-' . $name : null,
            'sort' => 0, 'created_at' => $date, 'updated_at' => now()]);
        $row('Oldest', 'I have been saving with them for two years and the branch staff explain everything patiently.', 4, true, '2026-09-01 10:00:00');
        $row('Newest', 'Good', 5, true, '2026-12-01 10:00:00', 'google_play');
        $row('Middle', 'Very useful app for gold saving', 5, true, '2026-11-01 10:00:00');
        $row('Hidden', 'Unpublished review', 5, false, '2026-12-03 10:00:00', 'google_play');
        $row('Empty', '', 5, true, '2026-12-03 10:00:00');

        $res = $this->getJson('/api/v1/testimonials')->assertOk();
        // the review date decides the order, not the length; unpublished and empty ones are left out
        $this->assertSame(['Newest', 'Middle', 'Oldest'], collect($res->json('data'))->pluck('name')->all());
        $this->assertTrue($res->json('data.0.from_play_store'));
        $this->assertSame('2026-12-01', $res->json('data.0.date'));
        $this->assertEquals(4.7, $res->json('average'));
        $this->assertSame(3, $res->json('total'));

        // never more than sixty, and the average still speaks for all of them
        foreach (range(1, 70) as $i) {
            $row('Bulk ' . $i, 'Nice service number ' . $i, 5, true, '2026-10-01 10:00:00');
        }
        $res = $this->getJson('/api/v1/testimonials')->assertOk();
        $this->assertCount(60, $res->json('data'));
        $this->assertSame('Newest', $res->json('data.0.name'));
        $this->assertSame('Middle', $res->json('data.1.name'));
        $this->assertSame(73, $res->json('total'));
    }
}
