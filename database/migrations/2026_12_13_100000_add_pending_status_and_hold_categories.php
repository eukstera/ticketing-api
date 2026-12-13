<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds the "Pending" ticket status (id 9, a ticket on hold waiting for parts) and the "On Hold Date"
     * (13) and "Resumed Date" (14) timeline categories. Production gets them from migrate --force because
     * the deploy does not run the seeder. An empty table is a fresh install: the seeders create every
     * row there, ids included.
     */
    public function up(): void
    {
        $this->add('status', 'label', 9, 'Pending');
        $this->add('date_categories', 'category', 13, 'On Hold Date');
        $this->add('date_categories', 'category', 14, 'Resumed Date');
    }

    public function down(): void
    {
        DB::table('date_categories')->whereIn('category', ['On Hold Date', 'Resumed Date'])->delete();
        DB::table('status')->where('label', 'Pending')->delete();
    }

    private function add(string $table, string $column, int $id, string $name): void
    {
        if (! DB::table($table)->exists() || DB::table($table)->where($column, $name)->exists()) {
            return;
        }

        $now = now();
        $row = [$column => $name, 'status' => true, 'created_at' => $now, 'updated_at' => $now];

        DB::table($table)->insert(DB::table($table)->where('id', $id)->exists() ? $row : ['id' => $id] + $row);
    }
};
