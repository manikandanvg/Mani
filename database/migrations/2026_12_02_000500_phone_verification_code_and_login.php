<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-02 — OTP-less sign-in. A verification attempt now carries
 *   · sms_code   the short code the app puts in the pre-filled SMS (the fallback when the
 *                missed call cannot get through); the server checks it;
 *   · secret     known only to the phone that started the attempt — it alone can turn the
 *                verified attempt into a sign-in;
 *   · consumed_at  a verified attempt signs in once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_verifications', function (Blueprint $table) {
            if (! Schema::hasColumn('phone_verifications', 'sms_code')) {
                $table->string('sms_code', 12)->nullable();
                $table->string('secret', 64)->nullable();
                $table->string('verified_by', 8)->nullable();   // call | sms
                $table->timestamp('consumed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('phone_verifications', function (Blueprint $table) {
            if (Schema::hasColumn('phone_verifications', 'sms_code')) {
                $table->dropColumn(['sms_code', 'secret', 'verified_by', 'consumed_at']);
            }
        });
    }
};
