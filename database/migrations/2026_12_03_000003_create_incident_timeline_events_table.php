<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('incident_timeline_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('incident_id')->constrained('incidents')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 50);
            $table->text('description');
            $table->json('metadata')->nullable();
            $table->string('idempotency_key', 120)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['incident_id', 'idempotency_key'], 'unique_incident_timeline_idempotency');
            $table->index(['incident_id', 'created_at', 'id'], 'idx_timeline_incident_chronology');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('incident_timeline_events');
    }
};
