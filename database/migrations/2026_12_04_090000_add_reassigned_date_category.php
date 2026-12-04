<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds the "Reassigned Date" timeline category (id 12) that a Section Head's change of the assigned
     * personnel writes. Production gets it from migrate --force because the deploy does not run the seeder.
     * An empty table is a fresh install: the seeders create every category there, ids included.
     */
    public function up(): void
    {
        if (! DB::table('date_categories')->exists() || DB::table('date_categories')->where('category', 'Reassigned Date')->exists()) {
            return;
        }

        $now = now();
        $row = ['category' => 'Reassigned Date', 'status' => true, 'created_at' => $now, 'updated_at' => $now];

        DB::table('date_categories')->insert(DB::table('date_categories')->where('id', 12)->exists() ? $row : ['id' => 12] + $row);
    }

    public function down(): void
    {
        DB::table('date_categories')->where('category', 'Reassigned Date')->delete();
    }
};
