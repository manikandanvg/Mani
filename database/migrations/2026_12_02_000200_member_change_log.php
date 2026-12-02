<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-02: a distributor may change their own bank details and profile picture in the
 * app. Every such change is logged ("Distributor Change Log" under Cloud Data). The bank
 * account now also carries the account holder's name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            if (! Schema::hasColumn('members', 'bank_holder')) {
                $table->string('bank_holder', 150)->nullable()->after('bank_name');
            }
        });

        if (! Schema::hasTable('member_changes')) {
            Schema::create('member_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('member_id')->index();
                $table->string('kind', 12)->index();          // bank | photo
                $table->json('old')->nullable();
                $table->json('new')->nullable();
                $table->boolean('is_first')->default(false);  // first entry, not a change
                $table->string('source', 12)->default('admin');   // app | admin
                $table->unsignedBigInteger('changed_by')->nullable();
                $table->string('changed_by_name', 150)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('member_changes');
        Schema::table('members', function (Blueprint $table) {
            if (Schema::hasColumn('members', 'bank_holder')) {
                $table->dropColumn('bank_holder');
            }
        });
    }
};
