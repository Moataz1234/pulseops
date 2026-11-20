<?php

namespace Tests\Feature\Projects;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_projects_index(): void
    {
        $response = $this->get('/projects');

        $response->assertRedirect('/login');
    }

    public function test_guest_cannot_create_project(): void
    {
        $response = $this->post('/projects', [
            'name' => 'Acme App',
        ]);

        $response->assertRedirect('/login');
        $this->assertDatabaseCount('projects', 0);
    }

    public function test_guest_cannot_view_a_project(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Acme App',
            'slug' => 'acme-app',
            'api_key_hash' => hash('sha256', 'plx_live_dummykey'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $response = $this->get("/projects/{$project->id}");

        $response->assertRedirect('/login');
    }

    public function test_authenticated_user_can_list_own_projects(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $userProject = Project::create([
            'user_id' => $user->id,
            'name' => 'User Project',
            'slug' => 'user-project',
            'api_key_hash' => hash('sha256', 'key1'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $otherProject = Project::create([
            'user_id' => $otherUser->id,
            'name' => 'Other Project',
            'slug' => 'other-project',
            'api_key_hash' => hash('sha256', 'key2'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $response = $this->actingAs($user)->get('/projects');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Projects/Index', false)
            ->has('projects', 1)
            ->where('projects.0.id', (string) $userProject->id)
            ->where('projects.0.name', 'User Project')
            ->where('projects.0.slug', 'user-project')
            ->missing('projects.0.api_key_hash')
            ->missing('projects.0.api_key')
        );
    }

    public function test_user_cannot_access_another_users_project(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $project = Project::create([
            'user_id' => $owner->id,
            'name' => 'Secret Project',
            'slug' => 'secret-project',
            'api_key_hash' => hash('sha256', 'key1'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $response = $this->actingAs($otherUser)->get("/projects/{$project->id}");

        $response->assertForbidden();
    }

    public function test_authenticated_user_can_view_own_project(): void
    {
        $user = User::factory()->create();

        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'My Project',
            'slug' => 'my-project',
            'api_key_hash' => hash('sha256', 'key1'),
            'api_key_prefix' => 'plx_live_',
        ]);

        // Can access via ULID id
        $responseById = $this->actingAs($user)->get("/projects/{$project->id}");
        $responseById->assertOk();
        $responseById->assertInertia(fn (Assert $page) => $page
            ->component('Projects/Show', false)
            ->where('project.id', (string) $project->id)
            ->where('project.name', 'My Project')
            ->where('project.slug', 'my-project')
            ->missing('project.api_key_hash')
            ->missing('project.api_key')
        );

        // Can access via slug
        $responseBySlug = $this->actingAs($user)->get("/projects/{$project->slug}");
        $responseBySlug->assertOk();
    }

    public function test_valid_project_creation(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', [
            'name' => 'Production API',
            'slug' => 'production-api',
        ]);

        $project = Project::first();
        $this->assertNotNull($project);
        $this->assertEquals($user->id, $project->user_id);
        $this->assertEquals('Production API', $project->name);
        $this->assertEquals('production-api', $project->slug);

        // Verify ULID format (26 characters, lowercase/uppercase alphanumeric)
        $this->assertEquals(26, strlen($project->id));

        $response->assertRedirect("/projects/{$project->id}");
    }

    public function test_invalid_data_validation(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/projects', [
            'name' => '',
        ]);

        $response->assertSessionHasErrors(['name']);
        $this->assertDatabaseCount('projects', 0);
    }

    public function test_api_key_hash_is_stored_and_plaintext_is_not(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', [
            'name' => 'Security Test Project',
        ]);

        $project = Project::first();
        $this->assertNotNull($project);

        // Hash must be 64 characters (SHA-256)
        $this->assertEquals(64, strlen($project->api_key_hash));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $project->api_key_hash);
        $this->assertEquals('plx_live_', $project->api_key_prefix);

        // Raw attributes in database must not contain plaintext key
        $attributes = $project->getAttributes();
        $this->assertArrayNotHasKey('api_key', $attributes);
        $this->assertArrayNotHasKey('key', $attributes);
    }

    public function test_no_sensitive_fields_in_inertia_props(): void
    {
        $user = User::factory()->create();

        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Prop Safety Project',
            'slug' => 'prop-safety-project',
            'api_key_hash' => hash('sha256', 'plx_live_verysecretstring'),
            'api_key_prefix' => 'plx_live_',
        ]);

        // Index route prop inspection
        $indexResponse = $this->actingAs($user)->get('/projects');
        $indexResponse->assertOk();
        $indexProps = $indexResponse->viewData('page')['props'];
        $this->assertArrayHasKey('projects', $indexProps);
        $this->assertArrayNotHasKey('api_key_hash', $indexProps['projects'][0]);
        $this->assertArrayNotHasKey('api_key', $indexProps['projects'][0]);

        // Show route prop inspection
        $showResponse = $this->actingAs($user)->get("/projects/{$project->id}");
        $showResponse->assertOk();
        $showProps = $showResponse->viewData('page')['props'];
        $this->assertArrayHasKey('project', $showProps);
        $this->assertArrayNotHasKey('api_key_hash', $showProps['project']);
        $this->assertArrayNotHasKey('api_key', $showProps['project']);
    }

    public function test_duplicate_slug_behavior(): void
    {
        $user = User::factory()->create();

        // First project with name "Mobile App"
        $this->actingAs($user)->post('/projects', [
            'name' => 'Mobile App',
        ]);

        $project1 = Project::where('name', 'Mobile App')->first();
        $this->assertEquals('mobile-app', $project1->slug);

        // Second project with same name "Mobile App"
        $this->actingAs($user)->post('/projects', [
            'name' => 'Mobile App',
        ]);

        $project2 = Project::where('slug', 'mobile-app-1')->first();
        $this->assertNotNull($project2);
        $this->assertEquals('mobile-app-1', $project2->slug);

        // Third project with explicit colliding slug
        $this->actingAs($user)->post('/projects', [
            'name' => 'Another App',
            'slug' => 'mobile-app',
        ]);

        $project3 = Project::where('slug', 'mobile-app-2')->first();
        $this->assertNotNull($project3);
        $this->assertEquals('mobile-app-2', $project3->slug);
    }
}
