<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-04 — a Daily AutoPay that was started but never approved in the UPI app gets a
 * reminder (twice at most): how many were sent, and when the last one went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digi_autopays', function (Blueprint $table) {
            if (! Schema::hasColumn('digi_autopays', 'approval_reminders')) {
                $table->unsignedTinyInteger('approval_reminders')->default(0)->after('ended_reason');
                $table->timestamp('approval_reminded_at')->nullable()->after('approval_reminders');
            }
        });
    }

    public function down(): void
    {
        Schema::table('digi_autopays', function (Blueprint $table) {
            $table->dropColumn(['approval_reminders', 'approval_reminded_at']);
        });
    }
};
