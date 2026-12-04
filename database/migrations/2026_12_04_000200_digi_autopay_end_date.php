<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-04 — a Daily AutoPay started for a saving goal ENDS on the goal's date (the
 * mandate the customer approves in the UPI app ends that day too). Without a goal it runs the
 * full ten years. Plans started before this (no end date) keep the mandate they were approved with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digi_autopays', function (Blueprint $table) {
            if (! Schema::hasColumn('digi_autopays', 'ends_on')) {
                $table->date('ends_on')->nullable()->after('last_raised_on');
                $table->unsignedBigInteger('saving_goal_id')->nullable()->after('ends_on');
            }
        });
    }

    public function down(): void
    {
        Schema::table('digi_autopays', function (Blueprint $table) {
            $table->dropColumn(['ends_on', 'saving_goal_id']);
        });
    }
};
