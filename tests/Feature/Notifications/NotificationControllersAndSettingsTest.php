<?php

namespace Tests\Feature\Notifications;

use App\Models\Monitor;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotificationControllersAndSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $intruder;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->intruder = User::factory()->create(['email_verified_at' => now()]);

        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Settings Project',
            'slug' => 'settings-project',
            'api_key_hash' => hash('sha256', 'settings-key'),
            'api_key_prefix' => 'plx_live_',
        ]);
    }

    public function test_effective_defaults_do_not_write_to_database_on_get(): void
    {
        $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/notifications/settings")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/NotificationSettings', false)
                ->where('settings.in_app_enabled', true)
                ->where('settings.email_enabled', false)
                ->where('settings.webhook_enabled', false)
                ->where('settings.min_severity', 'warning')
                ->where('settings.has_webhook_secret', false)
                ->missing('settings.webhook_secret')
            );

        $this->assertDatabaseCount('project_notification_settings', 0);
    }

    public function test_settings_update_encrypts_secret_preserves_on_empty_and_increments_revision_on_change(): void
    {
        $this->actingAs($this->owner)
            ->put("/projects/{$this->project->id}/notifications/settings", [
                'in_app_enabled' => true,
                'email_enabled' => true,
                'webhook_enabled' => true,
                'webhook_url' => 'https://hooks.example.com/alerts',
                'webhook_secret' => 'strong-signing-secret-1234',
                'min_severity' => 'critical',
                'notify_on_opened' => true,
                'notify_on_reopened' => false,
                'notify_on_resolved' => true,
            ])
            ->assertRedirect("/projects/{$this->project->id}/notifications/settings")
            ->assertSessionHas('success');

        $setting = ProjectNotificationSetting::where('project_id', $this->project->id)->firstOrFail();
        $rawCiphertext = DB::table('project_notification_settings')->where('id', $setting->id)->value('webhook_secret');
        $this->assertNotEquals('strong-signing-secret-1234', $rawCiphertext);
        $this->assertEquals('strong-signing-secret-1234', $setting->webhook_secret);
        $this->assertEquals(1, $setting->webhook_config_revision);

        // Update with empty secret -> preserves existing secret and keeps revision 1
        $this->actingAs($this->owner)
            ->put("/projects/{$this->project->id}/notifications/settings", [
                'in_app_enabled' => true,
                'email_enabled' => false,
                'webhook_enabled' => true,
                'webhook_url' => 'https://hooks.example.com/alerts',
                'webhook_secret' => '',
                'min_severity' => 'warning',
                'notify_on_opened' => true,
                'notify_on_reopened' => true,
                'notify_on_resolved' => true,
            ])
            ->assertRedirect();

        $setting->refresh();
        $this->assertEquals('strong-signing-secret-1234', $setting->webhook_secret);
        $this->assertEquals(1, $setting->webhook_config_revision);

        // Rotate secret -> increments revision to 2
        $this->actingAs($this->owner)
            ->put("/projects/{$this->project->id}/notifications/settings", [
                'in_app_enabled' => true,
                'email_enabled' => false,
                'webhook_enabled' => true,
                'webhook_url' => 'https://hooks.example.com/alerts',
                'webhook_secret' => 'rotated-strong-secret-5678',
                'min_severity' => 'warning',
                'notify_on_opened' => true,
                'notify_on_reopened' => true,
                'notify_on_resolved' => true,
            ])
            ->assertRedirect();

        $setting->refresh();
        $this->assertEquals('rotated-strong-secret-5678', $setting->webhook_secret);
        $this->assertEquals(2, $setting->webhook_config_revision);
    }

    public function test_unauthorized_user_cannot_view_or_update_project_notification_settings(): void
    {
        $this->actingAs($this->intruder)
            ->get("/projects/{$this->project->id}/notifications/settings")
            ->assertForbidden();

        $this->actingAs($this->intruder)
            ->put("/projects/{$this->project->id}/notifications/settings", [
                'in_app_enabled' => false,
                'email_enabled' => false,
                'webhook_enabled' => false,
                'min_severity' => 'warning',
                'notify_on_opened' => true,
                'notify_on_reopened' => true,
                'notify_on_resolved' => true,
            ])
            ->assertForbidden();
    }

    public function test_in_app_notification_center_read_unread_and_authorization(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Web App',
            'url' => 'https://example.com',
            'status' => 'down',
            'is_active' => true,
        ]);

        // Triggers In-App notification synchronously via default sync test queue
        $incident = (new IncidentCorrelationService())->handleMonitorDown($this->project, $monitor, 'chk_1');

        $this->actingAs($this->owner)
            ->get('/notifications')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Notifications/Index', false)
                ->where('unread_count', 1)
                ->has('notifications.data', 1)
                ->where('notifications.data.0.incident_id', $incident->id)
                ->where('notifications.data.0.is_read', false)
            );

        // Global shared notifications.unread_count is present on other Inertia pages
        $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/notifications/settings")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('notifications.unread_count', 1)
            );

        $notificationId = $this->owner->notifications()->firstOrFail()->id;

        // Intruder cannot mark owner's notification read
        $this->actingAs($this->intruder)
            ->post("/notifications/{$notificationId}/read")
            ->assertNotFound();

        // Owner marks read
        $this->actingAs($this->owner)
            ->post("/notifications/{$notificationId}/read")
            ->assertRedirect();

        $this->assertEquals(0, $this->owner->unreadNotifications()->count());

        // Trigger another and mark all read
        (new IncidentCorrelationService())->handleMonitorRecovered($this->project, $monitor, 'chk_2');
        $this->assertEquals(1, $this->owner->unreadNotifications()->count());

        $this->actingAs($this->owner)
            ->post('/notifications/read-all')
            ->assertRedirect();

        $this->assertEquals(0, $this->owner->unreadNotifications()->count());
    }

    public function test_severity_threshold_and_event_toggles_filter_notifications(): void
    {
        Queue::fake();

        ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => true,
            'email_enabled' => false,
            'webhook_enabled' => false,
            'min_severity' => 'critical',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => false,
        ]);

        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Critical API',
            'url' => 'https://example.com',
            'status' => 'down',
            'is_active' => true,
        ]);

        // Critical opened -> enqueued
        (new IncidentCorrelationService())->handleMonitorDown($this->project, $monitor, 'chk_1');
        $this->assertDatabaseCount('notification_deliveries', 1);

        // Resolved with notify_on_resolved = false -> suppressed
        (new IncidentCorrelationService())->handleMonitorRecovered($this->project, $monitor, 'chk_2');
        $this->assertDatabaseCount('notification_deliveries', 1);
    }
}
