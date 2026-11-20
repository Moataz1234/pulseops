<?php

namespace Tests\Feature\Errors;

use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ErrorIssuePagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected User $otherUser;
    protected Project $project;
    protected ErrorIssue $issue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->otherUser = User::factory()->create();

        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Web App',
            'slug' => 'web-app',
            'api_key_hash' => hash('sha256', 'dummykey'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->issue = ErrorIssue::create([
            'project_id' => $this->project->id,
            'fingerprint' => hash('sha256', 'fp1'),
            'exception_class' => 'ErrorException',
            'message' => 'Undefined variable $user',
            'file' => '/app/Services/AuthService.php',
            'line' => 20,
            'status' => 'unresolved',
            'occurrences_count' => 5,
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now(),
        ]);

        ErrorEvent::create([
            'error_issue_id' => $this->issue->id,
            'stack_trace' => [['file' => 'test.php', 'line' => 10]],
            'request_data' => ['url' => 'https://example.com/test', 'method' => 'GET'],
            'environment' => 'production',
            'occurred_at' => now(),
        ]);
    }

    public function test_guest_cannot_access_project_errors(): void
    {
        $this->get("/projects/{$this->project->id}/errors")
            ->assertRedirect('/login');

        $this->get("/projects/{$this->project->id}/errors/{$this->issue->id}")
            ->assertRedirect('/login');
    }

    public function test_unauthorized_user_cannot_view_another_users_errors(): void
    {
        $this->actingAs($this->otherUser)
            ->get("/projects/{$this->project->id}/errors")
            ->assertForbidden();

        $this->actingAs($this->otherUser)
            ->get("/projects/{$this->project->id}/errors/{$this->issue->id}")
            ->assertForbidden();
    }

    public function test_project_owner_can_view_errors_index_page(): void
    {
        $response = $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/errors");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Errors/Index', false)
            ->where('project.id', (string) $this->project->id)
            ->where('project.name', 'Web App')
            ->where('project.slug', 'web-app')
            ->has('issues', 1)
            ->where('issues.0.id', (string) $this->issue->id)
            ->where('issues.0.exception_class', 'ErrorException')
            ->where('issues.0.occurrences_count', 5)
            ->missing('project.api_key_hash')
            ->missing('project.key')
        );
    }

    public function test_project_owner_can_view_error_issue_show_page(): void
    {
        $response = $this->actingAs($this->owner)
            ->get("/projects/{$this->project->id}/errors/{$this->issue->id}");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Errors/Show', false)
            ->where('project.id', (string) $this->project->id)
            ->where('issue.id', (string) $this->issue->id)
            ->where('issue.exception_class', 'ErrorException')
            ->where('issue.occurrences_count', 5)
            ->has('events', 1)
            ->where('events.0.environment', 'production')
            ->missing('project.api_key_hash')
            ->missing('project.key')
        );
    }

    public function test_accessing_issue_belonging_to_another_project_returns_404(): void
    {
        $anotherProject = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Second Project',
            'slug' => 'second-project',
            'api_key_hash' => hash('sha256', 'dummykey2'),
            'api_key_prefix' => 'plx_live_',
        ]);

        // Requesting Issue from Project 1 through Project 2's URL path
        $response = $this->actingAs($this->owner)
            ->get("/projects/{$anotherProject->id}/errors/{$this->issue->id}");

        $response->assertNotFound();
    }
}
