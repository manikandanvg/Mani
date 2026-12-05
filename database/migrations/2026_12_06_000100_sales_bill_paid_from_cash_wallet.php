<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User 2026-12-06: a sales bill may be paid from the distributor's CASH WALLET (pay mode
 * "Cash wallet"). sales_invoices.payment_type gains 'wallet'; wallet_paid = what left the wallet
 * (INR base), put back when the bill is cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->enum('payment_type', ['cash', 'cheque', 'upi', 'fx', 'online', 'wallet'])->default('cash')->change();
            if (! Schema::hasColumn('sales_invoices', 'wallet_paid')) {
                $table->decimal('wallet_paid', 15, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            if (Schema::hasColumn('sales_invoices', 'wallet_paid')) {
                $table->dropColumn('wallet_paid');
            }
        });
    }
};
