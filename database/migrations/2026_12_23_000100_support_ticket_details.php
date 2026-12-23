<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User 2026-12-23: a change request (mobile number, name, switch of the account holder, PAN /
 * address …) is raised through a form — its data is kept on the ticket, not only in a sentence.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('support_tickets', 'details')) {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->json('details')->nullable()->after('attachments');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('support_tickets', 'details')) {
            Schema::table('support_tickets', function (Blueprint $table) {
                $table->dropColumn('details');
            });
        }
    }
};
