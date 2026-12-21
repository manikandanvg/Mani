<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expo Mela, board 2026-12-21: every cart row names the jewellery the customer wants to buy, and a
 * Spot Booker row records how many coins the distributor holds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expo_entry_items', function (Blueprint $table) {
            $table->string('description', 200)->nullable()->after('reference');
            $table->unsignedInteger('coins_held')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('expo_entry_items', fn (Blueprint $table) => $table->dropColumn(['description', 'coins_held']));
    }
};
