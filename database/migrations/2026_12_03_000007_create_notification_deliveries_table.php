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
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUlid('incident_id')->constrained('incidents')->cascadeOnDelete();
            $table->foreignId('timeline_event_id')->constrained('incident_timeline_events')->cascadeOnDelete();
            $table->string('event_type', 30);
            $table->string('channel', 20);
            $table->string('status', 20)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(3);
            $table->timestamp('next_retry_at')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->text('error_message')->nullable();
            $table->json('payload_snapshot')->nullable();
            $table->string('recipient_snapshot', 255)->nullable();
            $table->unsignedInteger('webhook_config_revision')->nullable();
            $table->string('claim_token', 64)->nullable()->unique('unique_delivery_claim_token');
            $table->timestamps();

            $table->unique(['timeline_event_id', 'channel'], 'unique_delivery_event_channel');
            $table->index(['project_id', 'created_at'], 'idx_deliveries_project_created');
            $table->index(['status', 'next_retry_at'], 'idx_deliveries_status_retry');
            $table->index(['status', 'processing_started_at'], 'idx_deliveries_status_stale');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
    }
};
