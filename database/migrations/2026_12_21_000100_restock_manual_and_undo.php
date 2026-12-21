<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-21 (Raise restock order complaints):
 *
 *   stock_given_manually  Head Office approved the order with "Stock already given manually" —
 *                         the order is closed as approved and NO stock was added.
 *   undone_by             Head Office took an approved restock back ("Undo restock"): the order
 *                         is cancelled and every stock entry it made is reversed. cancelled_by
 *                         stays for the dealer's own cancel (those leave Head Office's list).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_order_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('branch_order_requests', 'stock_given_manually')) {
                $table->boolean('stock_given_manually')->default(false)->after('status');
            }
            if (! Schema::hasColumn('branch_order_requests', 'undone_by')) {
                $table->unsignedBigInteger('undone_by')->nullable()->after('cancelled_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('branch_order_requests', function (Blueprint $table) {
            $table->dropColumn(['stock_given_manually', 'undone_by']);
        });
    }
};
