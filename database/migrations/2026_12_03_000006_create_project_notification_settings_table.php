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
        Schema::create('project_notification_settings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('project_id')
                ->unique('unique_notification_settings_project')
                ->constrained('projects')
                ->cascadeOnDelete();
            $table->boolean('in_app_enabled')->default(true);
            $table->boolean('email_enabled')->default(false);
            $table->boolean('webhook_enabled')->default(false);
            $table->string('webhook_url', 2048)->nullable();
            $table->text('webhook_secret')->nullable();
            $table->string('min_severity', 20)->default('warning');
            $table->boolean('notify_on_opened')->default(true);
            $table->boolean('notify_on_reopened')->default(true);
            $table->boolean('notify_on_resolved')->default(true);
            $table->unsignedInteger('webhook_config_revision')->default(1);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('project_notification_settings');
    }
};
