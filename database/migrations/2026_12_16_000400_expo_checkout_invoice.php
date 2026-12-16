<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Expo checkout (user 2026-12-16): the distributor's code, the Head Office tax invoice, and the undo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expo_sales', function (Blueprint $table) {
            $table->timestamp('otp_verified_at')->nullable();
            $table->json('paid_with')->nullable();                    // [{label, amount}] — stays readable after an undo
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
        });
        // priced like the sales cart: weight × rate + making + wastage, then GST; `amount` = the line total
        Schema::table('expo_sale_lines', function (Blueprint $table) {
            $table->string('metal', 10)->default('gold');
            $table->decimal('rate', 12, 2)->default(0);
            $table->decimal('making_pct', 8, 3)->default(0);
            $table->decimal('wastage_pct', 8, 3)->default(0);
            $table->decimal('value', 15, 2)->default(0);
            $table->decimal('making', 15, 2)->default(0);
            $table->decimal('wastage', 15, 2)->default(0);
            $table->decimal('gst', 15, 2)->default(0);
        });
        Schema::table('redemption_invoices', fn (Blueprint $table) => $table->foreignId('expo_sale_id')->nullable()->constrained('expo_sales')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('redemption_invoices', fn (Blueprint $table) => $table->dropConstrainedForeignId('expo_sale_id'));
        Schema::table('expo_sale_lines', fn (Blueprint $table) => $table->dropColumn(['metal', 'rate', 'making_pct', 'wastage_pct', 'value', 'making', 'wastage', 'gst']));
        Schema::table('expo_sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['otp_verified_at', 'paid_with', 'cancelled_at', 'cancel_reason']);
        });
    }
};
