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
        Schema::table('incident_timeline_events', function (Blueprint $table) {
            $table->index(['type', 'created_at'], 'idx_timeline_type_created');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('incident_timeline_events', function (Blueprint $table) {
            $table->dropIndex('idx_timeline_type_created');
        });
    }
};
