<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-02 (growth batch).
 *
 *  1. reminder_log — one row per reminder sent (contract maturity, Gold Saving instalment), so
 *     the daily job never tells a distributor the same thing twice.
 *  2. saving_goals — "40 g of gold by my daughter's wedding": a target weight and date on the
 *     Digi Market purse; the app works out what to put aside each day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reminder_log')) {
            Schema::create('reminder_log', function (Blueprint $table) {
                $table->id();
                $table->string('key', 120)->unique();     // maturity:{contract}:{days} · gs-due:{bond}:{due no}:{days}
                $table->foreignId('member_id')->index();
                $table->timestamp('sent_at');
            });
        }
        if (! Schema::hasTable('saving_goals')) {
            Schema::create('saving_goals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('member_id')->index();
                $table->string('title', 80);
                $table->string('metal', 8);                               // gold | silver
                $table->decimal('target_grams', 12, 4);
                $table->date('target_date');
                $table->decimal('start_grams', 12, 4)->default(0);        // the purse when the goal was set
                $table->string('status', 10)->default('active')->index(); // active | achieved | closed
                $table->timestamp('achieved_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('saving_goals');
        Schema::dropIfExists('reminder_log');
    }
};
