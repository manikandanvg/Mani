<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-05.
 *
 * 1) sales_returns: a return made on a PENDING QR (coins not available) — the QR it used, the
 *    redemption invoice raised and cancelled for it, and the value added to the branch cash stock.
 * 2) redemption_invoices.excess_amount: what the redemption bill came to OVER the QR's worth,
 *    deducted from the redeeming branch's cash stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            if (! Schema::hasColumn('sales_returns', 'redeemable_qr_id')) {
                $table->unsignedBigInteger('redeemable_qr_id')->nullable()->index();
            }
            if (! Schema::hasColumn('sales_returns', 'redemption_invoice_id')) {
                $table->unsignedBigInteger('redemption_invoice_id')->nullable();
            }
            if (! Schema::hasColumn('sales_returns', 'cash_stock_credit')) {
                $table->decimal('cash_stock_credit', 15, 2)->nullable();
            }
        });

        Schema::table('redemption_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('redemption_invoices', 'excess_amount')) {
                $table->decimal('excess_amount', 15, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            foreach (['redeemable_qr_id', 'redemption_invoice_id', 'cash_stock_credit'] as $column) {
                if (Schema::hasColumn('sales_returns', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::table('redemption_invoices', function (Blueprint $table) {
            if (Schema::hasColumn('redemption_invoices', 'excess_amount')) {
                $table->dropColumn('excess_amount');
            }
        });
    }
};
