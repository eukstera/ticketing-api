<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Overdue now only means late to resolve a taken ticket. Tickets that went Overdue because nobody
     * took them (status Overdue, no assigned user) go back to Open, where only the take timer applies.
     * Safe to run again: it only touches rows that still match. tickets:promote-overdue heals the same way.
     */
    public function up(): void
    {
        $overdue = DB::table('status')->where('label', 'Overdue')->value('id');
        $open = DB::table('status')->where('label', 'Open')->value('id');

        if ($overdue === null || $open === null) {
            return;
        }

        DB::table('tickets')->where('status_id', $overdue)->whereNull('assigned_user')->update(['status_id' => $open]);
    }

    /**
     * Not reversible: the rows cannot be told apart from tickets that were Open all along.
     */
    public function down(): void
    {
        //
    }
};
