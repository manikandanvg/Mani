<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-08 — advance bookings are made against a SCHEME: the value booked is the
 * scheme's minimum × 1 … 10, the advance paid with the booking is at least 10 % of it, and every
 * payment carries its receipt (an image or a PDF).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advance_bookings', function (Blueprint $table) {
            if (! Schema::hasColumn('advance_bookings', 'plan_id')) {
                $table->unsignedBigInteger('plan_id')->nullable()->after('catalog_product_id');   // the scheme booked
            }
        });
        Schema::table('advance_booking_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('advance_booking_payments', 'attachment')) {
                $table->string('attachment', 255)->nullable()->after('note');   // receipt on the private disk
            }
        });
    }

    public function down(): void
    {
        Schema::table('advance_bookings', function (Blueprint $table) {
            if (Schema::hasColumn('advance_bookings', 'plan_id')) {
                $table->dropColumn('plan_id');
            }
        });
        Schema::table('advance_booking_payments', function (Blueprint $table) {
            if (Schema::hasColumn('advance_booking_payments', 'attachment')) {
                $table->dropColumn('attachment');
            }
        });
    }
};
