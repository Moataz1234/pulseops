<?php

namespace Tests\Feature\Projects;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectApiKeyLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_time_plaintext_key_delivery_on_project_creation(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', [
            'name' => 'Monitoring Service',
            'slug' => 'monitoring-service',
        ]);

        $project = Project::where('slug', 'monitoring-service')->firstOrFail();

        // 1. Assert session contains newApiKey right after POST
        $response->assertSessionHas('newApiKey');
        $sessionData = session('newApiKey');
        $this->assertEquals((string) $project->id, $sessionData['project_id']);
        $this->assertStringStartsWith('plx_live_', $sessionData['key']);
        $this->assertEquals(hash('sha256', $sessionData['key']), $project->api_key_hash);

        // 2. Assert Inertia delivery on redirect
        $followResponse = $this->actingAs($user)->get("/projects/{$project->id}");
        $followResponse->assertOk();
        $followResponse->assertInertia(fn (Assert $page) => $page
            ->component('Projects/Show', false)
            ->where('project.id', (string) $project->id)
            ->where('flash.newApiKey.project_id', (string) $project->id)
            ->where('flash.newApiKey.key', $sessionData['key'])
        );
    }

    public function test_plaintext_key_never_stored_in_database(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', [
            'name' => 'Secure DB Project',
        ]);

        $project = Project::firstOrFail();
        $rawAttributes = $project->getAttributes();

        // Database only has hash and prefix
        $this->assertEquals(64, strlen($rawAttributes['api_key_hash']));
        $this->assertEquals('plx_live_', $rawAttributes['api_key_prefix']);
        $this->assertArrayNotHasKey('api_key', $rawAttributes);
        $this->assertArrayNotHasKey('plain_api_key', $rawAttributes);
        $this->assertArrayNotHasKey('key', $rawAttributes);
    }

    public function test_key_rotation_invalidates_old_hash_and_provides_new_key(): void
    {
        $user = User::factory()->create();

        $initialPlainKey = 'plx_live_initialkey12345678901234567890';
        $oldHash = hash('sha256', $initialPlainKey);

        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Rotatable Project',
            'slug' => 'rotatable-project',
            'api_key_hash' => $oldHash,
            'api_key_prefix' => 'plx_live_',
        ]);

        $response = $this->actingAs($user)->post("/projects/{$project->id}/rotate-key");

        $response->assertRedirect("/projects/{$project->id}");
        $response->assertSessionHas('newApiKey');

        $sessionData = session('newApiKey');
        $newPlainKey = $sessionData['key'];

        $project->refresh();

        // Old hash is completely invalidated
        $this->assertNotEquals($oldHash, $project->api_key_hash);
        // New hash matches the new plain key
        $this->assertEquals(hash('sha256', $newPlainKey), $project->api_key_hash);
        $this->assertStringStartsWith('plx_live_', $newPlainKey);

        // Delivered once to owner via Inertia props
        $followResponse = $this->actingAs($user)->get("/projects/{$project->id}");
        $followResponse->assertOk();
        $followResponse->assertInertia(fn (Assert $page) => $page
            ->component('Projects/Show', false)
            ->where('flash.newApiKey.project_id', (string) $project->id)
            ->where('flash.newApiKey.key', $newPlainKey)
        );
    }

    public function test_unauthorized_user_cannot_rotate_api_key(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $originalHash = hash('sha256', 'plx_live_originalkey12345');

        $project = Project::create([
            'user_id' => $owner->id,
            'name' => 'Private Project',
            'slug' => 'private-project',
            'api_key_hash' => $originalHash,
            'api_key_prefix' => 'plx_live_',
        ]);

        // Another authenticated user is forbidden (403)
        $response = $this->actingAs($intruder)->post("/projects/{$project->id}/rotate-key");
        $response->assertForbidden();

        // Hash remains intact
        $project->refresh();
        $this->assertEquals($originalHash, $project->api_key_hash);
    }

    public function test_guest_cannot_rotate_api_key(): void
    {
        $owner = User::factory()->create();

        $originalHash = hash('sha256', 'plx_live_originalkey12345');

        $project = Project::create([
            'user_id' => $owner->id,
            'name' => 'Private Project',
            'slug' => 'private-project',
            'api_key_hash' => $originalHash,
            'api_key_prefix' => 'plx_live_',
        ]);

        // Unauthenticated guest is redirected to login (302)
        $response = $this->post("/projects/{$project->id}/rotate-key");
        $response->assertRedirect('/login');

        // Hash remains intact
        $project->refresh();
        $this->assertEquals($originalHash, $project->api_key_hash);
    }

    public function test_no_secret_in_ordinary_inertia_props(): void
    {
        $user = User::factory()->create();

        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Standard Project',
            'slug' => 'standard-project',
            'api_key_hash' => hash('sha256', 'secret_hash_not_for_display'),
            'api_key_prefix' => 'plx_live_',
        ]);

        // Index page has no flash secret and no model secret
        $indexResponse = $this->actingAs($user)->get('/projects');
        $indexResponse->assertOk();
        $indexResponse->assertInertia(fn (Assert $page) => $page
            ->component('Projects/Index', false)
            ->where('flash.newApiKey', null)
            ->missing('projects.0.api_key_hash')
            ->missing('projects.0.key')
        );

        // Show page has no flash secret on normal visit
        $showResponse = $this->actingAs($user)->get("/projects/{$project->id}");
        $showResponse->assertOk();
        $showResponse->assertInertia(fn (Assert $page) => $page
            ->component('Projects/Show', false)
            ->where('flash.newApiKey', null)
            ->missing('project.api_key_hash')
            ->missing('project.key')
        );
    }

    public function test_one_time_reveal_consumption_behavior(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', [
            'name' => 'Single Reveal App',
        ]);

        $project = Project::firstOrFail();

        // First GET after creation receives the one-time key
        $firstVisit = $this->actingAs($user)->get("/projects/{$project->id}");
        $firstVisit->assertOk();
        $firstVisit->assertInertia(fn (Assert $page) => $page
            ->has('flash.newApiKey')
            ->where('flash.newApiKey.project_id', (string) $project->id)
        );

        // Second GET (e.g. reload or back navigation) receives null because key was consumed
        $secondVisit = $this->actingAs($user)->get("/projects/{$project->id}");
        $secondVisit->assertOk();
        $secondVisit->assertInertia(fn (Assert $page) => $page
            ->where('flash.newApiKey', null)
        );
    }

    public function test_explicit_consume_key_endpoint_clears_session(): void
    {
        $user = User::factory()->create();

        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Consume Test',
            'slug' => 'consume-test',
            'api_key_hash' => hash('sha256', 'testkey'),
            'api_key_prefix' => 'plx_live_',
        ]);

        // Populate session flash
        session(['newApiKey' => [
            'project_id' => (string) $project->id,
            'key' => 'plx_live_somekey',
        ]]);

        $response = $this->actingAs($user)->post("/projects/{$project->id}/consume-key");
        $response->assertRedirect("/projects/{$project->id}");
        $this->assertNull(session('newApiKey'));
    }

    public function test_key_not_leaked_to_different_authenticated_user_even_if_session_tampered(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $project = Project::create([
            'user_id' => $owner->id,
            'name' => 'Owner Project',
            'slug' => 'owner-project',
            'api_key_hash' => hash('sha256', 'owner_key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $intruderProject = Project::create([
            'user_id' => $intruder->id,
            'name' => 'Intruder Project',
            'slug' => 'intruder-project',
            'api_key_hash' => hash('sha256', 'intruder_key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        // Manually place owner's project newApiKey in session, but request made by intruder
        session(['newApiKey' => [
            'project_id' => (string) $project->id,
            'key' => 'plx_live_ownersecret',
        ]]);

        $response = $this->actingAs($intruder)->get("/projects/{$intruderProject->id}");
        $response->assertOk();
        // Intruder must NEVER receive owner's newApiKey prop
        $response->assertInertia(fn (Assert $page) => $page
            ->where('flash.newApiKey', null)
        );
    }

    public function test_parallel_tab_navigation_does_not_prematurely_consume_key(): void
    {
        $user = User::factory()->create();

        // 1. Project is created (key flashed in session)
        $this->actingAs($user)->post('/projects', [
            'name' => 'Multi Tab Project',
        ]);

        $project = Project::firstOrFail();

        // 2. Tab 2 requests /projects (Index page) while key is still unconsumed
        $indexResponse = $this->actingAs($user)->get('/projects');
        $indexResponse->assertOk();
        // Index does not receive the key
        $indexResponse->assertInertia(fn (Assert $page) => $page
            ->where('flash.newApiKey', null)
        );

        // 3. Tab 1 now navigates to the project show page
        $showResponse = $this->actingAs($user)->get("/projects/{$project->id}");
        $showResponse->assertOk();
        // Target show page successfully receives the key
        $showResponse->assertInertia(fn (Assert $page) => $page
            ->has('flash.newApiKey')
            ->where('flash.newApiKey.project_id', (string) $project->id)
        );

        // 4. Subsequent visit is consumed
        $subsequentResponse = $this->actingAs($user)->get("/projects/{$project->id}");
        $subsequentResponse->assertInertia(fn (Assert $page) => $page
            ->where('flash.newApiKey', null)
        );
    }

    public function test_no_secret_in_validation_error_responses(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', [
            'name' => '', // triggers validation error
        ]);

        $response->assertSessionHasErrors(['name']);
        $response->assertSessionMissing('newApiKey');
    }
}
