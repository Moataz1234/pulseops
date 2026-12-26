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
        Schema::table('error_events', function (Blueprint $table) {
            $table->timestamp('ingested_at')->nullable()->after('occurred_at');
            $table->index(['error_issue_id', 'ingested_at'], 'idx_error_events_issue_ingested');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('error_events', function (Blueprint $table) {
            $table->dropIndex('idx_error_events_issue_ingested');
            $table->dropColumn('ingested_at');
        });
    }
};
