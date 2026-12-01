<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-11-29: an SMS can reach the server minutes after it was sent — the box holds 33
 * messages, the network queues the rest during a rush. Keep the network's own send time, so a text
 * sent inside the verification window still counts when it is delivered late.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_signals', function (Blueprint $table) {
            $table->timestamp('sent_at')->nullable()->after('body');   // SMS only: time the network stamped on it
        });
    }

    public function down(): void
    {
        Schema::table('phone_signals', function (Blueprint $table) {
            $table->dropColumn('sent_at');
        });
    }
};
