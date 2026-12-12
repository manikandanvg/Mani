<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// User 2026-12-12: "Merge branch tickets" button on Distributors Ticket (like "Merge duplicate
// chats"). A branch's tickets are folded into ONE ticket; the numbers of the tickets folded in
// stay on it — support_tickets.merged_ticket_nos — so a past ticket number is still found.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('support_tickets', 'merged_ticket_nos')) {
            Schema::table('support_tickets', fn (Blueprint $t) => $t->json('merged_ticket_nos')->nullable()->after('ticket_no'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('support_tickets', 'merged_ticket_nos')) {
            Schema::table('support_tickets', fn (Blueprint $t) => $t->dropColumn('merged_ticket_nos'));
        }
    }
};
