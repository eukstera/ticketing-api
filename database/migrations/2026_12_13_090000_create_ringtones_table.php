<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Uploaded alarm sounds. department_id null means every department. The file sits on the private
     * local disk under a random name; status false deactivates the sound and keeps the file.
     */
    public function up(): void
    {
        Schema::create('ringtones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('original_name');
            $table->string('path');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('uploaded_by')->constrained('users');
            $table->boolean('status')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ringtones');
    }
};
