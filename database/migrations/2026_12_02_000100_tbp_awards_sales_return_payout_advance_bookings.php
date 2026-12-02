<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-02.
 *
 *  1. TBP awards: the real settlement of a stage award — "already given" (recorded only) or
 *     credited to the distributor's cash wallet. One row per distributor per stage.
 *  2. Sales returns: the distributor's code (app inbox) is checked on the form before the return
 *     is saved, and the branch passes the amount it received on to the distributor's cash wallet.
 *  3. Advance bookings: a dealer holds money with Head Office towards gold / silver / cash
 *     stock, topped up until the target is reached; Head Office then approves (or rejects and
 *     returns the money to the branch Digi cash).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tbp_awards')) {
            Schema::create('tbp_awards', function (Blueprint $table) {
                $table->id();
                $table->foreignId('member_id')->index();
                $table->foreignId('rank_id');
                $table->decimal('amount', 14, 2)->default(0);
                $table->boolean('already_given')->default(false);   // true = recorded only, nothing credited
                $table->date('given_on');
                $table->string('note', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['member_id', 'rank_id']);
            });
        }

        Schema::table('sales_returns', function (Blueprint $table) {
            if (! Schema::hasColumn('sales_returns', 'otp_verified_at')) {
                $table->timestamp('otp_verified_at')->nullable();           // the distributor's code was checked on the form
                $table->decimal('disbursed_amount', 14, 2)->nullable();   // branch Digi cash → distributor cash wallet
                $table->timestamp('disbursed_at')->nullable();
                $table->unsignedBigInteger('disbursed_by')->nullable();
            }
        });

        if (! Schema::hasTable('advance_bookings')) {
            Schema::create('advance_bookings', function (Blueprint $table) {
                $table->id();
                $table->string('booking_no', 20)->unique();
                $table->foreignId('branch_id')->index();
                $table->string('kind', 10);                              // gold | silver | cash
                $table->unsignedBigInteger('catalog_product_id');        // the item wanted (cash = the cash-stock item)
                $table->unsignedBigInteger('order_request_id')->nullable();   // approved: the stock allocation it became
                $table->decimal('pieces', 14, 4)->nullable();
                $table->string('purpose', 255);
                $table->decimal('target_amount', 14, 2);
                $table->decimal('paid_amount', 14, 2)->default(0);       // sum of the top-ups
                $table->string('status', 12)->default('open')->index();  // open | approved | rejected
                $table->decimal('rate', 14, 2)->nullable();              // gold / silver: the rate of the approval day
                $table->decimal('grams', 14, 4)->nullable();
                $table->decimal('refunded_amount', 14, 2)->nullable();   // rejected: back to the branch Digi cash
                $table->string('decision_note', 255)->nullable();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();
            });
            Schema::create('advance_booking_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('advance_booking_id')->index();
                $table->decimal('amount', 14, 2);
                $table->string('urn_no', 60)->nullable()->index();
                $table->date('paid_on');
                $table->string('note', 255)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_booking_payments');
        Schema::dropIfExists('advance_bookings');
        Schema::dropIfExists('tbp_awards');
        Schema::table('sales_returns', function (Blueprint $table) {
            if (Schema::hasColumn('sales_returns', 'otp_verified_at')) {
                $table->dropColumn(['otp_verified_at', 'disbursed_amount', 'disbursed_at', 'disbursed_by']);
            }
        });
    }
};
