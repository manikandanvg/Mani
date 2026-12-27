<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-27 (Raise restock order): the dealer chooses what it gets for a redemption —
 * the stock back, or the invoice amount in its branch Digi cash.
 *
 *   digi_credit   not null = "I need the branch Digi wallet": on approval this amount is credited
 *                 to the branch Digi cash and NO stock is added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_order_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('branch_order_requests', 'digi_credit')) {
                $table->decimal('digi_credit', 15, 2)->nullable()->after('grand_total');
            }
        });
    }

    public function down(): void
    {
        Schema::table('branch_order_requests', function (Blueprint $table) {
            $table->dropColumn('digi_credit');
        });
    }
};
