<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Board 2026-12-09 — G12 Forward: the old software had no settlement, so an ended contract was
 * "renewed" by opening a NEW contract that carries the old amount plus a small top-up. The old
 * contract is then not settled on its own: it is marked as carried over into the new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_contracts', function (Blueprint $table) {
            if (! Schema::hasColumn('member_contracts', 'carried_into_id')) {
                $table->unsignedBigInteger('carried_into_id')->nullable()->index();   // the follow-on contract
                $table->date('carried_on')->nullable();
                $table->unsignedBigInteger('carried_by')->nullable();
                $table->string('carried_note', 255)->nullable();
                $table->string('carried_from_status', 20)->nullable();                // what it was before, for the undo
            }
        });
    }

    public function down(): void
    {
        Schema::table('member_contracts', function (Blueprint $table) {
            foreach (['carried_into_id', 'carried_on', 'carried_by', 'carried_note', 'carried_from_status'] as $column) {
                if (Schema::hasColumn('member_contracts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
