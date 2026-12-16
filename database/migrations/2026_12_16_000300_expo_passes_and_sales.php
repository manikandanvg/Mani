<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Expo Mela: Premium Pass per participant, attendance register (one row per day) and the jewellery checkout. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expo_participants', function (Blueprint $table) {
            $table->string('pass_no', 30)->nullable()->unique();
            $table->string('pass_code', 40)->nullable()->unique();    // what the QR holds: random, never shown as text
            $table->dateTime('pass_issued_at')->nullable();
        });

        Schema::create('expo_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_participant_id')->constrained('expo_participants')->cascadeOnDelete();
            $table->date('day');
            $table->dateTime('entered_at');
            $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['expo_participant_id', 'day']);
        });

        Schema::create('expo_sales', function (Blueprint $table) {
            $table->id();
            $table->string('sale_no', 30)->nullable()->unique();
            $table->foreignId('expo_id')->constrained('expos');
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('member_id')->constrained('members');
            $table->decimal('total', 15, 2);                          // jewellery
            $table->decimal('credit_used', 15, 2)->default(0);        // paid by frozen bills / QRs / wallets
            $table->decimal('collected', 15, 2)->default(0);          // balance taken on the spot
            $table->decimal('cash_returned', 15, 2)->default(0);      // not needed: back to the cash wallet
            $table->json('payments')->nullable();                     // [{mode, amount, reference}]
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('expo_sale_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_sale_id')->constrained('expo_sales')->cascadeOnDelete();
            $table->string('store', 150)->nullable();
            $table->string('description', 200);
            $table->decimal('net_weight', 12, 4)->default(0);
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });

        Schema::table('expo_entry_items', function (Blueprint $table) {
            $table->foreignId('expo_sale_id')->nullable()->constrained('expo_sales')->nullOnDelete();   // used at the checkout
            $table->decimal('used_amount', 15, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('expo_entry_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('expo_sale_id');
            $table->dropColumn('used_amount');
        });
        Schema::dropIfExists('expo_sale_lines');
        Schema::dropIfExists('expo_sales');
        Schema::dropIfExists('expo_attendances');
        Schema::table('expo_participants', function (Blueprint $table) {
            $table->dropUnique(['pass_no']);
            $table->dropUnique(['pass_code']);
            $table->dropColumn(['pass_no', 'pass_code', 'pass_issued_at']);
        });
    }
};
