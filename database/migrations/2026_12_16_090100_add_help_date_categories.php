<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CATEGORIES = [15 => 'Help Requested Date', 16 => 'Helper Joined Date', 17 => 'Helper Removed Date'];

    /**
     * Adds the timeline categories of the buddy system (ids 15 to 17). Production gets them from
     * migrate --force because the deploy does not run the seeder. An empty table is a fresh install: the
     * seeders create every category there, ids included.
     */
    public function up(): void
    {
        if (! DB::table('date_categories')->exists()) {
            return;
        }

        $now = now();

        foreach (self::CATEGORIES as $id => $category) {
            if (DB::table('date_categories')->where('category', $category)->exists()) {
                continue;
            }

            $row = ['category' => $category, 'status' => true, 'created_at' => $now, 'updated_at' => $now];
            DB::table('date_categories')->insert(DB::table('date_categories')->where('id', $id)->exists() ? $row : ['id' => $id] + $row);
        }
    }

    public function down(): void
    {
        DB::table('date_categories')->whereIn('category', self::CATEGORIES)->delete();
    }
};
