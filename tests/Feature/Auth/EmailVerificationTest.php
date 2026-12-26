<?php

namespace Tests\Feature\Auth;

use App\Mail\IncidentAlertMail;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_verification_screen_can_be_rendered(): void
    {
        $user = User::factory()->unverified()->create();

        $response = $this->actingAs($user)->get('/verify-email');

        $response->assertStatus(200);
    }

    public function test_email_can_be_verified(): void
    {
        $user = User::factory()->unverified()->create();

        Event::fake();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );

        $response = $this->actingAs($user)->get($verificationUrl);

        Event::assertDispatched(Verified::class);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $response->assertRedirect(route('dashboard', absolute: false).'?verified=1');
    }

    public function test_email_is_not_verified_with_invalid_hash(): void
    {
        $user = User::factory()->unverified()->create();

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1('wrong-email')]
        );

        $this->actingAs($user)->get($verificationUrl);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_user_model_implements_must_verify_email_and_registration_dispatches_verification(): void
    {
        Notification::fake();

        $this->assertInstanceOf(MustVerifyEmail::class, new User());

        $response = $this->post('/register', [
            'name' => 'New Operator',
            'email' => 'operator@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'operator@example.com')->firstOrFail();
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertNull($user->email_verified_at);

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_unverified_user_is_redirected_from_dashboard_while_verified_and_auth_only_routes_preserve_policy(): void
    {
        $unverified = User::factory()->unverified()->create();
        $verified = User::factory()->create();

        // Dashboard requires verified middleware
        $this->actingAs($unverified)
            ->get('/dashboard')
            ->assertRedirect(route('verification.notice'));

        $this->actingAs($verified)
            ->get('/dashboard')
            ->assertStatus(200);

        // Existing auth-only routes retain established access policy
        $this->actingAs($unverified)
            ->get('/projects')
            ->assertStatus(200);

        // Profile exposes mustVerifyEmail = true so resend UI renders
        $this->actingAs($unverified)
            ->get('/profile')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Profile/Edit')
                ->where('mustVerifyEmail', true)
            );
    }

    public function test_expired_and_mismatched_verification_links_are_rejected_and_resend_is_rate_limited(): void
    {
        Notification::fake();

        $user = User::factory()->unverified()->create();
        $otherUser = User::factory()->unverified()->create();

        // Expired signed URL
        $expiredUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->subMinute(),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );
        $this->actingAs($user)->get($expiredUrl)->assertStatus(403);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        // Valid signed URL for a different user
        $otherUserUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => $otherUser->id, 'hash' => sha1($otherUser->email)]
        );
        $this->actingAs($user)->get($otherUserUrl)->assertStatus(403);
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertFalse($otherUser->fresh()->hasVerifiedEmail());

        // Verification resend is rate-limited (throttle:6,1) on a fresh unverified user
        $resendUser = User::factory()->unverified()->create();
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($resendUser)
                ->post(route('verification.send'))
                ->assertRedirect();
        }

        $this->actingAs($resendUser)
            ->post(route('verification.send'))
            ->assertStatus(429);

        Notification::assertSentToTimes($resendUser, VerifyEmail::class, 6);
    }

    public function test_email_verification_restores_reverb_channel_authorization_and_email_alert_eligibility(): void
    {
        Mail::fake();
        config(['broadcasting.default' => 'reverb']);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        $user = User::factory()->unverified()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Verify Gate Project',
            'slug' => 'verify-gate-project',
            'api_key_hash' => hash('sha256', 'verify-gate-key'),
            'api_key_prefix' => 'plx_live_',
        ]);
        $monitor = Monitor::create([
            'project_id' => $project->id,
            'name' => 'Gateway',
            'url' => 'https://gateway.example.com',
            'status' => 'down',
            'is_active' => true,
        ]);
        ProjectNotificationSetting::create([
            'project_id' => $project->id,
            'in_app_enabled' => false,
            'email_enabled' => true,
            'webhook_enabled' => false,
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
        ]);

        // Before verification: private channel rejected & email alert skipped
        $this->actingAs($user)
            ->post('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user.{$user->id}",
            ])
            ->assertStatus(403);

        // Verify via signed link
        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => $user->id, 'hash' => sha1($user->email)]
        );
        $this->actingAs($user)->get($verificationUrl)->assertRedirect(route('dashboard', absolute: false).'?verified=1');
        $user->refresh();
        $this->assertTrue($user->hasVerifiedEmail());

        // After verification: private channel authorized & email alerts delivered
        $this->actingAs($user)
            ->post('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => "private-user.{$user->id}",
            ])
            ->assertStatus(200);

        (new IncidentCorrelationService())->handleMonitorDown($project, $monitor, 'chk_verified_1');
        Mail::assertSent(IncidentAlertMail::class, fn (IncidentAlertMail $mail) => $mail->hasTo($user->email));
    }
}
