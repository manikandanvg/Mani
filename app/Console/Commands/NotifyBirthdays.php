<?php

namespace App\Console\Commands;

use App\Models\Member;
use App\Services\Push\Notifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Birthday greetings (board 2026-08-11; on the scheduler since 2026-12-04 — it used to live only
 * in the once-a-day cron:run, which the live server does not call). Push + inbox to every active
 * distributor whose birthday is today; once a year each (reminder_log), so running it again —
 * or from both the scheduler and cron:run — never greets twice.
 */
class NotifyBirthdays extends Command
{
    protected $signature = 'notify:birthdays {--dry-run : Count only, send nothing}';

    protected $description = 'Send today\'s birthday greetings to distributors';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $sent = 0;
        Member::where('status', 'active')->whereNotNull('dob')
            ->whereMonth('dob', now()->month)->whereDay('dob', now()->day)
            // 1 January is the placeholder date of the old data (543 distributors): on that day
            // only somebody whose KYC was verified — a date Head Office has checked — is greeted.
            ->when(now()->month === 1 && now()->day === 1,
                fn ($q) => $q->where(fn ($w) => $w->where('pan_verified', true)->orWhere('aadhaar_verified', true)))
            ->chunkById(200, function ($members) use (&$sent, $dry) {
                foreach ($members as $member) {
                    $key = 'birthday:' . $member->id . ':' . now()->year;
                    if ($dry) {
                        $sent += DB::table('reminder_log')->where('key', $key)->exists() ? 0 : 1;

                        continue;
                    }
                    if (DB::table('reminder_log')->insertOrIgnore(['key' => $key, 'member_id' => $member->id, 'sent_at' => now()]) < 1) {
                        continue;
                    }
                    Notifier::to($member, 'news',
                        'Happy birthday, ' . ($member->name ?: 'from Lord Jeweller') . '! 🎉',
                        'The whole Lord Jeweller family wishes you a golden year ahead. Visit your branch for a special birthday welcome.');
                    $sent++;
                }
            });
        $this->info(($dry ? 'Would send' : 'Sent') . ' — birthday greetings: ' . $sent);

        return self::SUCCESS;
    }
}
