<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User 2026-12-23 — a vendor is sometimes paid in MATERIAL instead of money: the payment keeps
 * the material, its purity, the weight and the bullion price typed; amount = weight × price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_advance_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_advance_payments', 'material')) {
                $table->string('material', 20)->nullable()->after('mode');
                $table->string('purity', 20)->nullable()->after('material');
                $table->decimal('weight', 15, 4)->nullable()->after('purity');
                $table->decimal('rate', 15, 2)->nullable()->after('weight');
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('purchase_advance_payments', 'material')) {
            Schema::table('purchase_advance_payments', fn (Blueprint $table) => $table->dropColumn(['material', 'purity', 'weight', 'rate']));
        }
    }
};
