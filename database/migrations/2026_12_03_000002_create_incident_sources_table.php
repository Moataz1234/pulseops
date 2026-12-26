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
        Schema::create('incident_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('incident_id')->constrained('incidents')->cascadeOnDelete();
            $table->string('source_type', 50);
            $table->string('source_id', 36);
            $table->string('status', 20)->default('active');
            $table->timestamp('triggered_at')->nullable();
            $table->timestamp('recovered_at')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();

            $table->unique(['incident_id', 'source_type', 'source_id'], 'unique_incident_source');
            $table->index(['source_type', 'source_id', 'status'], 'idx_incident_sources_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('incident_sources');
    }
};
