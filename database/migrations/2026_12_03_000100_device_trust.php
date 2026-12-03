<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-03 — trusted device. What each phone in the Mobile Registry proved on its last
 * app open: its hardware key, its screen lock, the SIM of the registered number, and Google's
 * Play Integrity verdict.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_devices', function (Blueprint $table) {
            if (! Schema::hasColumn('mobile_devices', 'public_key')) {
                $table->text('public_key')->nullable();                 // base64 X.509 of the key made in the phone's Keystore
                $table->boolean('key_hardware')->nullable();            // the key lives in secure hardware
                $table->boolean('key_ok')->nullable();                  // the last challenge was signed by that key
                $table->boolean('screen_lock')->nullable();
                $table->string('sim_state', 12)->nullable();            // match | mismatch | unknown
                $table->json('integrity')->nullable();                  // Google's verdict, as decoded by the server
                $table->timestamp('integrity_checked_at')->nullable();
                $table->boolean('trust_ok')->nullable()->index();       // every check passed
                $table->string('trust_failed', 255)->nullable();        // what did not
                $table->timestamp('trust_checked_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('mobile_devices', function (Blueprint $table) {
            if (Schema::hasColumn('mobile_devices', 'public_key')) {
                $table->dropColumn(['public_key', 'key_hardware', 'key_ok', 'screen_lock', 'sim_state', 'integrity',
                    'integrity_checked_at', 'trust_ok', 'trust_failed', 'trust_checked_at']);
            }
        });
    }
};
