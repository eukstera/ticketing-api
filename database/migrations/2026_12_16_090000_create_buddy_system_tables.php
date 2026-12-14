<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The buddy system. ticket_handlers holds the buddies of a ticket (the lead stays in tickets.assigned_user),
     * help_requests the lead's calls for help, and help_events the notification feed of the help alarm.
     */
    public function up(): void
    {
        Schema::create('help_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets');
            $table->foreignId('requested_by')->constrained('users');
            $table->string('note', 255)->nullable();
            $table->string('status', 10)->default('open');
            $table->foreignId('accepted_by')->nullable()->constrained('users');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();

            $table->index(['ticket_id', 'status']);
        });

        Schema::create('ticket_handlers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets');
            $table->foreignId('user_id')->constrained('users');
            $table->string('added_via', 10);
            $table->foreignId('added_by')->nullable()->constrained('users');
            $table->foreignId('help_request_id')->nullable()->constrained('help_requests');
            $table->timestamps();

            $table->unique(['ticket_id', 'user_id']);
        });

        Schema::create('help_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->foreignId('ticket_id')->constrained('tickets');
            $table->foreignId('help_request_id')->nullable()->constrained('help_requests');
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->foreignId('target_user_id')->nullable()->constrained('users');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('target_user_id');
            $table->index(['department_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_events');
        Schema::dropIfExists('ticket_handlers');
        Schema::dropIfExists('help_requests');
    }
};
