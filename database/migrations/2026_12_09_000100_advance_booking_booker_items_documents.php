<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-09 — an advance booking names the BOOKER (name + phone, in place of the free
 * "purpose"), lists the stock items wanted (several, each with its units) and carries the
 * booker's documents (application form, Aadhaar, photograph, PAN …).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advance_bookings', function (Blueprint $table) {
            if (! Schema::hasColumn('advance_bookings', 'booker_name')) {
                $table->string('booker_name', 150)->nullable()->after('purpose');
            }
            if (! Schema::hasColumn('advance_bookings', 'booker_phone')) {
                $table->string('booker_phone', 20)->nullable()->after('booker_name');
            }
            if (! Schema::hasColumn('advance_bookings', 'items')) {
                $table->json('items')->nullable()->after('booker_phone');       // [{catalog_product_id, quantity, given?, value?}]
            }
            if (! Schema::hasColumn('advance_bookings', 'documents')) {
                $table->json('documents')->nullable()->after('items');          // paths on the private disk
            }
            $table->string('purpose', 255)->nullable()->change();               // bookings before 2026-12-09 keep theirs
        });
    }

    public function down(): void
    {
        Schema::table('advance_bookings', function (Blueprint $table) {
            foreach (['booker_name', 'booker_phone', 'items', 'documents'] as $column) {
                if (Schema::hasColumn('advance_bookings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
