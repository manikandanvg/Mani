<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User 2027-01-02: a record of every nightly `commission:daily-payout` run — totals per income,
 * the log file, and the entries each run settled (Commissions → Daily Payouts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_payout_runs', function (Blueprint $table) {
            $table->id();
            $table->date('from_date');                    // entries earned from
            $table->date('settled_upto');                 // … up to and including
            $table->string('status', 12)->default('running');   // running | done | partial | failed
            $table->unsignedInteger('entries')->default(0);
            $table->unsignedInteger('beneficiaries')->default(0);
            $table->decimal('gross', 15, 2)->default(0);
            $table->decimal('tds', 15, 2)->default(0);
            $table->decimal('service_charge', 15, 2)->default(0);
            $table->decimal('net', 15, 2)->default(0);
            $table->decimal('no_wallet', 15, 2)->default(0);    // net of margins marked paid with no member to credit
            $table->json('streams')->nullable();          // the same figures per income (+ seconds, error)
            $table->string('log_path')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index('settled_upto');
        });

        // plain indexed columns (no FK): a constrained column makes sqlite rebuild the table,
        // which the commission_entries view forbids; runs are never deleted anyway.
        Schema::table('commission_ledger', function (Blueprint $table) {
            $table->unsignedBigInteger('daily_payout_run_id')->nullable()->index();
        });
        Schema::table('reseller_commissions', function (Blueprint $table) {
            $table->unsignedBigInteger('daily_payout_run_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('commission_ledger', function (Blueprint $table) {
            $table->dropIndex(['daily_payout_run_id']);
            $table->dropColumn('daily_payout_run_id');
        });
        Schema::table('reseller_commissions', function (Blueprint $table) {
            $table->dropIndex(['daily_payout_run_id']);
            $table->dropColumn('daily_payout_run_id');
        });
        Schema::dropIfExists('daily_payout_runs');
    }
};
