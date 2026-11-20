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
        Schema::create('error_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('error_issue_id')->constrained('error_issues')->cascadeOnDelete();
            $table->json('stack_trace');
            $table->json('request_data')->nullable();
            $table->json('user_context')->nullable();
            $table->string('environment', 50)->default('production');
            $table->timestamp('occurred_at')->nullable()->index();
            $table->timestamps();

            $table->index(['error_issue_id', 'occurred_at'], 'idx_error_events_issue_occurred');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('error_events');
    }
};
