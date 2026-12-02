<?php

namespace App\Console\Commands;

use App\Services\Payroll\AttendanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Board 2026-12-02: attendance closes at 7 PM. Whoever checked in and did not tap "out" is
 * closed automatically as an improper checkout (no check-out time is written).
 *
 *   php artisan attendance:auto-close              # today
 *   php artisan attendance:auto-close --date=2026-12-01
 */
class AttendanceAutoClose extends Command
{
    protected $signature = 'attendance:auto-close {--date= : Day to close (default today)}';

    protected $description = 'Close the day\'s open attendance check-ins as improper checkouts (7 PM)';

    public function handle(AttendanceService $attendance): int
    {
        $day = $this->option('date') ? Carbon::parse($this->option('date')) : Carbon::today();
        $n = $attendance->closeOpenRecords($day);
        $this->info("Attendance of {$day->toDateString()}: {$n} open check-in(s) closed as improper checkout.");

        return self::SUCCESS;
    }
}
