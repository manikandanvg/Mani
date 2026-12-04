<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-04 — a memo is pushed to thousands of phones, which is far more than one page
 * request can carry. Saving a memo now QUEUES it; the server's timer (or `php artisan memo:send`)
 * sends it in the background, remembering how far it got so it can carry on after a stop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memos', function (Blueprint $table) {
            if (! Schema::hasColumn('memos', 'send_status')) {
                $table->string('send_status', 10)->default('sent')->index();   // queued | sending | sent
                $table->unsignedBigInteger('send_cursor')->default(0);         // the last member id handled
                $table->timestamp('send_started_at')->nullable();
            }
        });
        // a memo never sent before this change (no sent_at) is waiting, not sent
        DB::table('memos')->whereNull('sent_at')->update(['send_status' => 'queued']);
    }

    public function down(): void
    {
        Schema::table('memos', function (Blueprint $table) {
            if (Schema::hasColumn('memos', 'send_status')) {
                $table->dropColumn(['send_status', 'send_cursor', 'send_started_at']);
            }
        });
    }
};
