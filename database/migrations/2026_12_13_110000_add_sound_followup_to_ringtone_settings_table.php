<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The third alarm sound, rung when a requester asks for a follow-up. Null means "inherit", like
     * sound and sound_urgent.
     */
    public function up(): void
    {
        Schema::table('ringtone_settings', function (Blueprint $table) {
            $table->string('sound_followup', 40)->nullable()->after('sound_urgent');
        });
    }

    public function down(): void
    {
        Schema::table('ringtone_settings', function (Blueprint $table) {
            $table->dropColumn('sound_followup');
        });
    }
};
