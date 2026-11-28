<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-11-28: the L-BOX Pro's own SIM replaces Exotel for number verification. A member
 * gives the box a MISSED CALL (main route) or sends it an SMS (fallback when the line is busy);
 * the box reports the sender and the server matches it with the pending verification.
 *
 * Every call and SMS the box reports is kept here — matched or not — so HQ has the full register
 * of what reached the SIM.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->string('type', 10);                               // call | sms
            $table->string('sender', 40);                             // as the modem reported it
            $table->string('phone', 15)->nullable();                  // last 10 digits, when it is a usable number
            $table->text('body')->nullable();                         // SMS text (decoded); null for a call
            $table->string('result', 20);                             // verified | unmatched | ignored
            $table->foreignId('phone_verification_id')->nullable()->constrained('phone_verifications')->nullOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->timestamps();
            $table->index(['phone', 'created_at']);
            $table->index(['type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_signals');
    }
};
