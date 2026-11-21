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
        Schema::table('monitors', function (Blueprint $table) {
            $table->timestamp('claimed_at')->nullable()->after('next_check_at');
            $table->index(['is_active', 'next_check_at', 'claimed_at'], 'idx_monitors_due_claim');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table) {
            $table->dropIndex('idx_monitors_due_claim');
            $table->dropColumn('claimed_at');
        });
    }
};
