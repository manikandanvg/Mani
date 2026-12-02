<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-02 — Digi Market AutoPay (app only): a distributor invests a fixed AMOUNT every
 * day through a UPI AutoPay mandate (Razorpay Recurring Payments). One row per mandate, one row
 * per daily debit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('digi_autopays')) {
            Schema::create('digi_autopays', function (Blueprint $table) {
                $table->id();
                $table->foreignId('member_id')->index();
                $table->string('metal', 8);                               // gold | silver
                $table->decimal('amount', 12, 2);                         // ₹ a day
                // created (waiting for the UPI approval) | pending (approved in the app, bank yet to
                // confirm) | active | paused | cancelled | rejected
                $table->string('status', 12)->default('created')->index();
                $table->string('razorpay_customer_id', 40)->nullable();
                $table->string('razorpay_order_id', 40)->nullable()->index();   // the authorisation order
                $table->string('razorpay_token_id', 40)->nullable()->index();
                $table->date('last_raised_on')->nullable();               // the last day a debit was raised
                $table->timestamp('activated_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->string('ended_reason', 255)->nullable();
                $table->timestamps();
            });
            Schema::create('digi_autopay_charges', function (Blueprint $table) {
                $table->id();
                $table->foreignId('digi_autopay_id')->index();
                $table->foreignId('member_id')->index();
                $table->date('raised_on');                                // the day the debit was raised
                $table->decimal('amount', 12, 2);
                $table->string('razorpay_order_id', 40)->unique();
                $table->string('razorpay_payment_id', 40)->nullable()->index();
                $table->string('status', 10)->default('raised')->index(); // raised | captured | failed
                $table->unsignedBigInteger('digi_gold_purchase_id')->nullable();
                $table->string('failure_reason', 255)->nullable();
                $table->boolean('is_first')->default(false);              // the amount paid while approving the mandate
                $table->timestamps();
                $table->unique(['digi_autopay_id', 'raised_on']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('digi_autopay_charges');
        Schema::dropIfExists('digi_autopays');
    }
};
