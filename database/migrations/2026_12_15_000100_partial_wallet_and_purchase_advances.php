<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-15.
 *
 * 1) sales_invoices.payment_type gains 'partial' — a bill paid partly from a distributor's cash
 *    wallet (wallet_paid, INR base) and the rest in cash at the branch.
 * 2) rd_entries — how a Gold Saving renewal was paid: branch cash, cash wallet, or both.
 * 3) advance_bookings.booker_area.
 * 4) purchase_advances + purchase_advance_payments — advance payment vouchers to vendors.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->enum('payment_type', ['cash', 'cheque', 'upi', 'fx', 'online', 'wallet', 'partial'])->default('cash')->change();
        });

        Schema::table('rd_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('rd_entries', 'payment_mode')) {
                $table->string('payment_mode', 20)->default('cash')->index();
                $table->decimal('wallet_paid', 15, 2)->nullable();
                $table->unsignedBigInteger('wallet_member_id')->nullable()->index();
            }
        });

        Schema::table('advance_bookings', function (Blueprint $table) {
            if (! Schema::hasColumn('advance_bookings', 'booker_area')) {
                $table->string('booker_area', 150)->nullable();
            }
        });

        if (! Schema::hasTable('purchase_advances')) {
            Schema::create('purchase_advances', function (Blueprint $table) {
                $table->id();
                $table->string('voucher_no', 30)->unique();
                $table->date('voucher_date');
                $table->foreignId('vendor_id')->constrained('vendors');
                $table->string('item_type', 20)->default('jewelry');
                $table->string('material', 20);
                $table->string('job_title', 200);
                $table->foreignId('catalog_product_id')->nullable()->constrained('catalog_products')->nullOnDelete();
                $table->string('purity', 20)->nullable();
                $table->decimal('rate', 15, 2);
                $table->decimal('quantity', 15, 4);
                $table->string('unit', 5)->default('g');
                $table->decimal('net_total', 15, 2);
                $table->decimal('paid_amount', 15, 2)->default(0);
                $table->date('expected_on')->nullable();
                $table->json('attachments')->nullable();
                $table->text('notes')->nullable();
                $table->string('status', 20)->default('open')->index();
                $table->foreignId('purchase_id')->nullable()->constrained('purchases')->nullOnDelete();
                $table->decimal('refunded_amount', 15, 2)->nullable();
                $table->string('closing_note', 255)->nullable();
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('purchase_advance_payments')) {
            Schema::create('purchase_advance_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_advance_id')->constrained('purchase_advances')->cascadeOnDelete();
                $table->decimal('amount', 15, 2);
                $table->string('mode', 20)->default('bank');
                $table->string('reference_no', 60)->nullable()->index();
                $table->date('paid_on');
                $table->string('attachment')->nullable();
                $table->string('note', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_advance_payments');
        Schema::dropIfExists('purchase_advances');
        if (Schema::hasColumn('advance_bookings', 'booker_area')) {
            Schema::table('advance_bookings', fn (Blueprint $table) => $table->dropColumn('booker_area'));
        }
        if (Schema::hasColumn('rd_entries', 'payment_mode')) {
            Schema::table('rd_entries', function (Blueprint $table) {
                $table->dropIndex(['payment_mode']);
                $table->dropIndex(['wallet_member_id']);
                $table->dropColumn(['payment_mode', 'wallet_paid', 'wallet_member_id']);
            });
        }
        // payment_type keeps 'partial': narrowing the enum would blank the bills that use it
    }
};
