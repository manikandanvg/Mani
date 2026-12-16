<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expo Mela, second board ruling of 2026-12-16: one fee per participant on the expo (no options);
 * a branch files ONE application per expo — a cart over many distributors plus the people it
 * brings — which is frozen on submission and approved by Head Office.
 */
return new class extends Migration
{
    public function up(): void
    {
        // the first version took money per participant: never drop a record of that
        if (Schema::hasTable('expo_participants') && DB::table('expo_participants')->exists()) {
            throw new RuntimeException('expo_participants holds participants of the first Expo version — remove them on screen (their cost goes back) and clear the table before this migration.');
        }
        Schema::table('expos', function (Blueprint $table) {
            $table->decimal('participant_fee', 12, 2)->default(0)->after('expected_participants');
        });
        // an expo created with options keeps the price of its dearest one as the fee
        foreach (DB::table('expo_options')->selectRaw('expo_id, MAX(price) AS price')->groupBy('expo_id')->get() as $o) {
            DB::table('expos')->where('id', $o->expo_id)->update(['participant_fee' => $o->price]);
        }
        Schema::dropIfExists('expo_participant_items');
        Schema::dropIfExists('expo_participants');
        Schema::dropIfExists('expo_options');

        Schema::create('expo_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_id')->constrained('expos')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches');
            $table->string('status', 20)->default('draft')->index();   // draft / submitted / correcting / approved / rejected / cancelled
            $table->unsignedInteger('revision')->default(0);           // goes up on every submission
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reject_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['expo_id', 'branch_id']);
        });

        Schema::create('expo_entry_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_entry_id')->constrained('expo_entries')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members');
            $table->string('type', 20);                               // bill / bill_qr / settlement_qr / digi_wallet / cash_wallet
            $table->foreignId('redeemable_qr_id')->nullable()->constrained('redeemable_qrs')->nullOnDelete();
            $table->string('invoice_no', 60)->nullable()->index();
            $table->string('reference', 60)->nullable();              // what the cart shows: QR code / bill number
            $table->string('metal', 10)->nullable();                  // Digi wallet: gold / silver
            $table->json('lines')->nullable();                        // [{name, pieces, grams}]
            $table->decimal('pieces', 12, 4)->default(0);
            $table->decimal('gold_grams', 12, 4)->default(0);
            $table->decimal('silver_grams', 12, 4)->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->dateTime('held_at')->nullable()->index();         // frozen: QR / bill blocked, wallet money taken out
            $table->timestamps();
        });

        Schema::create('expo_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_entry_id')->constrained('expo_entries')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('members');
            $table->decimal('fee', 12, 2)->default(0);
            $table->dateTime('charged_at')->nullable();               // the fee left the branch cash stock
            $table->timestamps();
            $table->unique(['expo_entry_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expo_participants');
        Schema::dropIfExists('expo_entry_items');
        Schema::dropIfExists('expo_entries');
        Schema::table('expos', fn (Blueprint $table) => $table->dropColumn('participant_fee'));
    }
};
