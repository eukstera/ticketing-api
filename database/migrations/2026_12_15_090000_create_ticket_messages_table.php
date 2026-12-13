<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The plain-text chat between a requester (who is not signed in) and the ICTS staff, per ticket. A
     * message flagged is_follow_up is a "please follow up" request; a staff reply fills answered_at and
     * answered_by on every unanswered one.
     */
    public function up(): void
    {
        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets');
            $table->string('sender', 10);
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('sender_name', 80);
            $table->text('body');
            $table->boolean('is_follow_up')->default(false);
            $table->timestamp('answered_at')->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['ticket_id', 'id']);
            $table->index(['ticket_id', 'is_follow_up', 'answered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_messages');
    }
};
