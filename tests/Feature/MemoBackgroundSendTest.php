<?php

namespace Tests\Feature;

use App\Filament\Resources\MemoResource;
use App\Models\Member;
use App\Models\Memo;
use App\Models\Rank;
use App\Services\Push\MemoSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Board 2026-12-04: a memo to many phones is queued and sent in the background / from the
 * console, carrying on from where it stopped; a small one is still sent at once.
 */
class MemoBackgroundSendTest extends TestCase
{
    use RefreshDatabase;

    /** $n active distributors who use the app (each has a push token). */
    protected function appUsers(int $n): void
    {
        $rank = Rank::firstOrCreate(['code' => 'MEMBER'], ['name' => ['en' => 'Distributor'], 'depth' => 0, 'is_active' => true])->id;
        $start = (int) Member::max('id');
        foreach (range(1, $n) as $i) {
            $m = Member::forceCreate(['member_code' => 'MB' . ($start + $i), 'name' => 'App user ' . $i, 'phone' => '90000' . str_pad((string) ($start + $i), 5, '0', STR_PAD_LEFT),
                'joined_on' => '2026-01-01', 'placement' => 'level', 'status' => 'active', 'rank_id' => $rank]);
            DB::table('device_tokens')->insert(['owner_type' => $m->getMorphClass(), 'owner_id' => $m->id, 'token' => 'tok-' . $m->id,
                'platform' => 'android', 'provider' => 'fcm', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function inboxCount(): int
    {
        return DB::table('notifications')->count();
    }

    public function test_a_small_memo_is_sent_at_once(): void
    {
        $this->appUsers(5);
        $memo = Memo::create(['title' => 'Small', 'body' => 'Hello', 'audience' => 'all']);

        $this->assertSame(5, MemoResource::broadcast($memo));
        $memo->refresh();
        $this->assertSame('sent', $memo->send_status);
        $this->assertNotNull($memo->sent_at);
        $this->assertSame(5, $this->inboxCount());
        $this->assertStringContainsString('Memo sent — 5', MemoResource::sendSummary($memo)[0]);
    }

    public function test_a_large_memo_is_queued_and_the_console_sends_it_resuming_where_it_stopped(): void
    {
        $this->appUsers(MemoSender::INSTANT_LIMIT + 150);   // 250 phones
        $memo = Memo::create(['title' => 'Big', 'body' => 'Rate change', 'audience' => 'all']);

        // saving only queues it: the page request sends nothing
        $this->assertSame(0, MemoResource::broadcast($memo));
        $this->assertSame('queued', $memo->fresh()->send_status);
        $this->assertSame(0, $this->inboxCount());
        $this->assertStringContainsString('Memo queued — 250', MemoResource::sendSummary($memo)[0]);
        $this->artisan('memo:send --list')->expectsOutputToContain('1 memo(s) waiting')->assertSuccessful();

        // a run that is cut short after its first batch keeps its place…
        $r = app(MemoSender::class)->send($memo, maxSeconds: 0);
        $this->assertSame(MemoSender::BATCH, $r['sent']);
        $this->assertFalse($r['done']);
        $memo->refresh();
        $this->assertSame('sending', $memo->send_status);
        $this->assertSame(MemoSender::BATCH, (int) $memo->sent_count);
        $this->assertGreaterThan(0, (int) $memo->send_cursor);

        // …and the console carries on from there: everyone once, nobody twice
        $this->artisan('memo:send')->expectsOutputToContain('finished')->assertSuccessful();
        $memo->refresh();
        $this->assertSame('sent', $memo->send_status);
        $this->assertSame(250, (int) $memo->sent_count);
        $this->assertSame(250, $this->inboxCount());
        $this->assertSame(250, DB::table('notifications')->distinct()->count('notifiable_id'));

        // nothing left to do; a second run sends nothing
        $this->artisan('memo:send')->expectsOutputToContain('Nothing is waiting')->assertSuccessful();
        $this->artisan('memo:send ' . $memo->id)->expectsOutputToContain('already sent')->assertSuccessful();
        $this->assertSame(250, $this->inboxCount());

        // "send again" is a deliberate act
        $this->artisan('memo:send ' . $memo->id . ' --again')->assertSuccessful();
        $this->assertSame(500, $this->inboxCount());
    }

    public function test_two_senders_do_not_take_the_same_memo(): void
    {
        $this->appUsers(120);
        $memo = Memo::create(['title' => 'Race', 'body' => 'x', 'audience' => 'all']);
        MemoSender::queue($memo);
        // another sender claimed it a moment ago and is still working
        $memo->update(['send_status' => 'sending', 'send_started_at' => now()]);

        $r = app(MemoSender::class)->send($memo);
        $this->assertSame(0, $r['sent']);
        $this->assertSame(0, $this->inboxCount());

        // a sender that died (no sign of life for 10 minutes) is taken over
        $memo->update(['send_started_at' => now()->subMinutes(11)]);
        $this->assertTrue(app(MemoSender::class)->send($memo)['done']);
        $this->assertSame(120, $this->inboxCount());
    }
}
