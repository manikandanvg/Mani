<?php

namespace Tests\Feature;

use App\Filament\Resources\SocialPostResource\Pages\CreateSocialPost;
use App\Filament\Resources\SocialPostResource\Pages\EditSocialPost;
use App\Filament\Resources\SocialPostResource\Pages\ListSocialPosts;
use App\Models\Member;
use App\Models\Rank;
use App\Models\SocialPost;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** 2026-12-25: Head Office posts (advertisements) carry photos, like the app's own posts. */
class CommunityPostPhotosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
        $this->admin = User::where('email', 'admin@lordicl.com')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_head_office_posts_with_photos_and_the_app_feed_carries_them(): void
    {
        Livewire::test(CreateSocialPost::class)
            ->fillForm([
                'title' => 'Pongal offer', 'body' => 'Making charges off', 'visibility' => 'members',
                'photos' => [UploadedFile::fake()->image('a.jpg', 300, 300), UploadedFile::fake()->image('b.jpg', 300, 300)],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = SocialPost::where('title', 'Pongal offer')->firstOrFail();
        $this->assertSame($this->admin->id, (int) $post->author_id);
        $paths = $post->media()->orderBy('sort')->pluck('path')->all();
        $this->assertCount(2, $paths);
        foreach ($paths as $path) {
            $this->assertStringStartsWith('community/', $path);
            Storage::disk('public')->assertExists($path);
        }
        $this->assertSame([0, 1], $post->media()->orderBy('sort')->pluck('sort')->map(fn ($s) => (int) $s)->all());

        Livewire::test(ListSocialPosts::class)->assertCanSeeTableRecords([$post]);

        // the app
        $member = Member::forceCreate(['member_code' => 'LJP01', 'name' => 'Reader', 'phone' => '9000000077', 'joined_on' => '2026-01-01',
            'placement' => 'level', 'status' => 'active', 'rank_id' => Rank::orderBy('depth')->value('id')]);
        Sanctum::actingAs($member, ['*'], 'sanctum');
        $row = collect($this->getJson('/api/v1/community/feed')->assertOk()->json('data'))->firstWhere('id', $post->id);
        $this->assertSame('announcement', $row['kind']);
        $this->assertCount(2, $row['images']);
        $this->assertStringContainsString($paths[0], $row['images'][0]);
    }

    public function test_editing_a_post_keeps_drops_and_adds_photos(): void
    {
        Livewire::test(CreateSocialPost::class)
            ->fillForm([
                'body' => 'Three', 'visibility' => 'private',
                'photos' => [UploadedFile::fake()->image('a.jpg', 300, 300), UploadedFile::fake()->image('b.jpg', 300, 300)],
            ])
            ->call('create')->assertHasNoFormErrors();
        $post = SocialPost::where('body', 'Three')->firstOrFail();
        [$first, $second] = $post->media()->orderBy('sort')->pluck('path')->all();

        $edit = Livewire::test(EditSocialPost::class, ['record' => $post->getRouteKey()]);
        $this->assertSame([$first, $second], array_values($edit->get('data.photos')));

        // nothing touched: the photos stay
        $edit->call('save')->assertHasNoFormErrors();
        $this->assertSame([$first, $second], $post->media()->orderBy('sort')->pluck('path')->all());

        // drop the first, add one
        Livewire::test(EditSocialPost::class, ['record' => $post->getRouteKey()])
            ->fillForm(['photos' => [$second, UploadedFile::fake()->image('c.jpg', 300, 300)]])
            ->call('save')->assertHasNoFormErrors();

        $now = $post->media()->orderBy('sort')->pluck('path')->all();
        $this->assertCount(2, $now);
        $this->assertContains($second, $now);           // kept
        Storage::disk('public')->assertMissing($first);
        foreach ($now as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }
}
