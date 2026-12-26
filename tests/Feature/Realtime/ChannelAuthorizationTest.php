<?php

namespace Tests\Feature\Realtime;

use App\Models\Project;
use App\Models\User;
use App\Services\Realtime\ReverbOriginNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChannelAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Enable real Reverb/Pusher HMAC channel auth signing for /broadcasting/auth tests
        // without opening any network connection, then re-register routes/channels.php on it.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => 'test-reverb-app-id',
        ]);

        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    private function createProjectFor(User $user): Project
    {
        return Project::create([
            'user_id' => $user->id,
            'name' => 'Test Project',
            'slug' => 'test-project-'.Str::lower(Str::random(6)),
            'api_key_hash' => hash('sha256', Str::random(40)),
            'api_key_prefix' => 'po_live_test',
        ]);
    }

    public function test_guest_cannot_authorize_private_user_or_project_channels(): void
    {
        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);

        $this->postJson('/broadcasting/auth', [
            'socket_id' => '12345.67890',
            'channel_name' => "private-user.{$owner->id}",
        ])->assertStatus(403);

        $this->postJson('/broadcasting/auth', [
            'socket_id' => '12345.67890',
            'channel_name' => "private-project.{$project->id}",
        ])->assertStatus(403);
    }

    public function test_unverified_user_cannot_authorize_own_channels(): void
    {
        $unverified = User::factory()->unverified()->create();
        $project = $this->createProjectFor($unverified);

        $this->actingAs($unverified)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-user.{$unverified->id}",
            ])
            ->assertStatus(403);

        $this->actingAs($unverified)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-project.{$project->id}",
            ])
            ->assertStatus(403);

        $this->actingAs($unverified)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-App.Models.User.{$unverified->id}",
            ])
            ->assertStatus(403);
    }

    public function test_verified_owner_can_authorize_own_user_and_project_channels(): void
    {
        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);

        $this->actingAs($owner)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-user.{$owner->id}",
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->actingAs($owner)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-project.{$project->id}",
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_verified_user_cannot_authorize_other_users_channels_or_projects(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $ownersProject = $this->createProjectFor($owner);

        // Another user's private user channel
        $this->actingAs($intruder)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-user.{$owner->id}",
            ])
            ->assertStatus(403);

        // Another user's private project channel
        $this->actingAs($intruder)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-project.{$ownersProject->id}",
            ])
            ->assertStatus(403);

        // Non-existent project ULID
        $missingUlid = (string) Str::ulid();
        $this->actingAs($intruder)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-project.{$missingUlid}",
            ])
            ->assertStatus(403);
    }

    public function test_noncanonical_user_channel_identifiers_are_rejected(): void
    {
        $owner = User::factory()->create();
        $id = (string) $owner->id;

        // Canonical default App.Models.User.{id} succeeds for verified owner
        $this->actingAs($owner)
            ->postJson('/broadcasting/auth', [
                'socket_id' => '12345.67890',
                'channel_name' => "private-App.Models.User.{$id}",
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $malformedUserIds = [
            "0{$id}",
            "00{$id}",
            "+{$id}",
            "{$id}e0",
            "{$id}abc",
            "{$id}-admin",
            '999999999999999999999999999',
            '0',
            '-1',
            'abc',
        ];

        foreach ($malformedUserIds as $badId) {
            $this->actingAs($owner)
                ->postJson('/broadcasting/auth', [
                    'socket_id' => '12345.67890',
                    'channel_name' => "private-user.{$badId}",
                ])
                ->assertStatus(403);

            $this->actingAs($owner)
                ->postJson('/broadcasting/auth', [
                    'socket_id' => '12345.67890',
                    'channel_name' => "private-App.Models.User.{$badId}",
                ])
                ->assertStatus(403);
        }
    }

    public function test_malformed_project_channel_identifiers_are_rejected(): void
    {
        $owner = User::factory()->create();
        $project = $this->createProjectFor($owner);

        $malformedProjectIds = [
            'not-a-ulid',
            '12345',
            $project->slug, // slug is not a ULID
            str_repeat('A', 40),
            '01INVALIDULIDWITHCHARS!!!',
        ];

        foreach ($malformedProjectIds as $badProjectId) {
            $this->actingAs($owner)
                ->postJson('/broadcasting/auth', [
                    'socket_id' => '12345.67890',
                    'channel_name' => "private-project.{$badProjectId}",
                ])
                ->assertStatus(403);
        }
    }

    public function test_reverb_origin_normalizer_handles_valid_hosts_ipv6_urls_wildcards_and_rejects_invalid(): void
    {
        $normalized = ReverbOriginNormalizer::normalizeList(
            'localhost, 127.0.0.1:8000, ::1, [2001:db8::1]:8443, https://App.Example.com:8443, http://[::1]:8000/, *.Sub.Example.com'
        );

        $this->assertSame([
            'localhost',
            '127.0.0.1',
            '[::1]',
            '[2001:db8::1]',
            'app.example.com',
            '*.sub.example.com',
        ], $normalized);

        // Verify normalized IPv6 matches PHP parse_url(..., PHP_URL_HOST) used by Reverb Server::verifyOrigin
        $this->assertSame('[::1]', parse_url('http://[::1]:8000', PHP_URL_HOST));
        $this->assertSame('[2001:db8::1]', parse_url('https://[2001:db8::1]:8443', PHP_URL_HOST));

        // Explicitly configured invalid entries must fail closed (never expand to '*')
        $invalid = ReverbOriginNormalizer::normalizeList(
            '*, *.*, *.com, javascript:alert(1), ftp://example.com, https://user:pass@example.com, https://example.com/path, 999.999.999.999, bad host, example.com:99999'
        );
        $this->assertSame([], $invalid);

        // Unset/empty REVERB_ALLOWED_ORIGINS falls back to APP_URL host (or localhost)
        $this->assertSame(['pulseops.example.com'], ReverbOriginNormalizer::normalizeList('', 'https://pulseops.example.com:8443'));
        $this->assertSame(['localhost'], ReverbOriginNormalizer::normalizeList(null, 'not-a-valid-url:::'));
    }
}
