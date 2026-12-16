<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Expo Mela (board 2026-12-16): the event, its participation options, who attends and what each intends to buy with. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expos', function (Blueprint $table) {
            $table->id();
            $table->string('expo_no', 30)->nullable()->unique();
            $table->string('name', 150);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->dateTime('booking_closes_at')->nullable();
            $table->string('venue', 200);
            $table->string('city', 100);
            $table->text('address')->nullable();
            $table->json('stores')->nullable();                       // partner jewellery stores
            $table->unsignedInteger('expected_participants')->default(0);
            $table->text('details')->nullable();
            $table->string('status', 20)->default('open')->index();   // open / closed / cancelled
            $table->string('cancel_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('expo_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_id')->constrained('expos')->cascadeOnDelete();
            $table->string('name', 100);
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();   // the savings scheme, if any
            $table->decimal('price', 12, 2)->default(0);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('expo_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_id')->constrained('expos')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('member_id')->constrained('members');
            $table->foreignId('expo_option_id')->nullable()->constrained('expo_options')->nullOnDelete();
            $table->string('option_name', 100);                       // name and price as they were on joining
            $table->decimal('fee', 12, 2)->default(0);
            $table->string('arrival_mode', 30);
            $table->decimal('gold_grams', 12, 4)->default(0);
            $table->decimal('silver_grams', 12, 4)->default(0);
            $table->decimal('total_value', 15, 2)->default(0);
            $table->string('note', 255)->nullable();
            $table->string('status', 20)->default('joined');          // joined / removed
            $table->string('removed_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['expo_id', 'status', 'branch_id']);
            $table->index(['expo_id', 'member_id']);
        });

        Schema::create('expo_participant_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expo_participant_id')->constrained('expo_participants')->cascadeOnDelete();
            $table->string('type', 20);
            $table->foreignId('redeemable_qr_id')->nullable()->constrained('redeemable_qrs')->nullOnDelete();
            $table->string('reference', 60)->nullable();              // the QR code
            $table->string('invoice_no', 60)->nullable();
            $table->string('scheme', 150)->nullable();
            $table->string('description', 500);
            $table->decimal('gold_grams', 12, 4)->default(0);
            $table->decimal('silver_grams', 12, 4)->default(0);
            $table->decimal('value', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expo_participant_items');
        Schema::dropIfExists('expo_participants');
        Schema::dropIfExists('expo_options');
        Schema::dropIfExists('expos');
    }
};
