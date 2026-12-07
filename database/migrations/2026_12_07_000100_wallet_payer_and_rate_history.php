<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-07.
 *
 * 1) sales_invoices.wallet_member_id — the distributor whose CASH WALLET paid the bill. It may be
 *    somebody else than the customer ("Distributor's cash wallet" pay mode).
 * 2) live_rate_history — every price the Live Rates page is saved with. The page edits one row
 *    in place, so until now no price of a past day was on record; a settlement QR taken back on
 *    Sales Returns is priced at the day its contract ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('sales_invoices', 'wallet_member_id')) {
                $table->unsignedBigInteger('wallet_member_id')->nullable()->index();
            }
        });
        // bills already paid from a wallet: it was the customer's own
        DB::table('sales_invoices')->where('wallet_paid', '>', 0)->whereNull('wallet_member_id')
            ->update(['wallet_member_id' => DB::raw('customer_member_id')]);

        if (! Schema::hasTable('live_rate_history')) {
            Schema::create('live_rate_history', function (Blueprint $table) {
                $table->id();
                $table->string('country', 5)->default('IN');
                $table->decimal('gold', 12, 2)->default(0);
                $table->decimal('silver', 12, 2)->default(0);
                $table->dateTime('effective_at');
                $table->timestamps();
                $table->index(['country', 'effective_at']);
            });
            foreach (DB::table('live_rates')->get() as $rate) {
                DB::table('live_rate_history')->insert(['country' => $rate->country ?: 'IN', 'gold' => (float) $rate->gold, 'silver' => (float) $rate->silver,
                    'effective_at' => $rate->effective_at ?: now(), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('live_rate_history');
        Schema::table('sales_invoices', function (Blueprint $table) {
            if (Schema::hasColumn('sales_invoices', 'wallet_member_id')) {
                $table->dropColumn('wallet_member_id');
            }
        });
    }
};
