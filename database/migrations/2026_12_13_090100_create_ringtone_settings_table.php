<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A row is either one user's own alarm choice (user_id) or a department default (department_id).
     * A null column means "inherit from the next level".
     */
    public function up(): void
    {
        Schema::create('ringtone_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->unique()->constrained('departments')->cascadeOnDelete();
            $table->string('sound', 40)->nullable();
            $table->string('sound_urgent', 40)->nullable();
            $table->unsignedTinyInteger('volume')->nullable();
            $table->boolean('repeat')->nullable();
            $table->boolean('enabled')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ringtone_settings');
    }
};
