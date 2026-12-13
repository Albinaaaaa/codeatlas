<?php

namespace Tests\Feature\Projects;

use App\Enums\ProjectSourceType;
use App\Models\LocalProjectSource;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ConfiguresGitHub;
use Tests\RefreshDatabase;
use Tests\TestCase;

class GitHubSelectionTest extends TestCase
{
    use ConfiguresGitHub, RefreshDatabase;

    private const INSTALL = ['installation_id' => 10];

    private const REPO = self::INSTALL + ['repository_id' => 44];

    private const CHOICE = self::REPO + ['branch' => 'feature/payment-integration'];

    private const SHA = '0123456789abcdef0123456789abcdef01234567';

    private const USER = ['id' => 10, 'app_id' => 123, 'account' => ['type' => 'User', 'login' => 'alice']];

    private const ORG = ['id' => 20, 'app_id' => 123, 'account' => ['type' => 'Organization', 'login' => 'team']];

    private const INSTALLATIONS = ['total_count' => 2, 'installations' => [self::USER, self::ORG]];

    private Project $project;

    private string $base;

    private string $key;

    private ResponseSequence $api;

    private function authorizeGitHub(int $lifetime = 3600): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $this->project = $owner->projects()->create(['name' => 'GitHub', 'slug' => 'github']);
        $this->base = "/projects/{$this->project->id}/github";
        $response = $this->post($this->base.'/authorize')->assertRedirect();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->api = Http::fakeSequence()
            ->push(['access_token' => 'user-token-marker', 'expires_in' => $lifetime, 'refresh_token' => 'refresh-marker'])
            ->push(['id' => 75, 'login' => 'alice'])->push(self::INSTALLATIONS);
        $this->get(route('github.callback', ['state' => $params['state'], 'code' => 'temporary']))->assertRedirectToRoute('projects.show', $this->project);
        $this->key = 'github:'.hash('sha256', $owner->id.':'.session()->getId().':123:test-client:context:'.$this->project->id);
    }

    private function repo(int $id = 44, string $name = 'payment', string $owner = 'alice', string $visibility = 'private'): array
    {
        return ['id' => $id, 'owner' => ['login' => $owner], 'name' => $name, 'full_name' => $owner.'/'.$name,
            'visibility' => $visibility, 'default_branch' => 'trunk', 'permissions' => ['pull' => true], 'url' => 'https://example.org/private-marker'];
    }

    private function access(?array $repo = null): ResponseSequence
    {
        return $this->api->push(self::INSTALLATIONS)->push(['total_count' => 1, 'repositories' => [$repo ?? $this->repo()]]);
    }

    private function choose(): void
    {
        $this->access()->push([['name' => self::CHOICE['branch']]]);
        $this->postJson($this->base.'/branches', self::REPO)->assertOk();
    }

    public function test_encrypted_authorization_and_selection_share_one_absolute_deadline(): void
    {
        $this->freezeTime();
        Queue::fake();
        Storage::fake('repository_snapshots');
        $this->authorizeGitHub();
        $payload = Cache::get($this->key);
        $this->assertStringNotContainsString('user-token-marker', $payload);
        $context = json_decode(Crypt::decryptString($payload), true);
        $this->assertSame('user-token-marker', $context['token']);
        $this->assertStringNotContainsString('refresh-marker', Crypt::decryptString($payload));
        $this->travel(9)->minutes();
        $this->choose();
        $this->access($this->repo(name: 'renamed'))->push(['name' => self::CHOICE['branch'], 'commit' => ['sha' => self::SHA, 'url' => 'private-marker']]);
        $selection = ['project_id' => $this->project->id, 'github_user_id' => 75, 'installation_id' => 10, 'repository_id' => 44,
            'owner' => 'alice', 'name' => 'renamed', 'full_name' => 'alice/renamed', 'visibility' => 'private', 'branch' => self::CHOICE['branch'],
            'sha' => self::SHA, 'validated_at' => now()->toIso8601String()];
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertOk()->assertExactJson(['selection' => $selection]);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/alice/renamed/branches/feature%2Fpayment-integration');
        foreach (Http::recorded() as [$r]) {
            if ($r->method() === 'GET') {
                $this->assertTrue($r->hasHeader('Authorization', 'Bearer user-token-marker'));
                $this->assertStringStartsWith('https://api.github.com/', $r->url());
            } else {
                $this->assertSame('https://github.com/login/oauth/access_token', $r->url());
            }
        }
        $this->get(route('projects.show', $this->project))->assertDontSee('user-token-marker')->assertDontSee('refresh-marker')
            ->assertInertia(fn (Assert $page) => $page->where('github.result.selection.sha', self::SHA)->missing('github.result.token')->missing('github.result.choice'));
        $this->assertDatabaseCount('project_sources', 0);
        $this->assertDatabaseCount('project_revisions', 0);
        $this->assertDatabaseCount('index_runs', 0);
        $this->assertSame([], Storage::disk('repository_snapshots')->allFiles());
        Queue::assertNothingPushed();
        $this->travel(61)->seconds();
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertStatus(410);
        $this->assertFalse(Cache::has($this->key));
    }

    public function test_repository_pages_are_user_scoped_filtered_and_sanitized(): void
    {
        $this->authorizeGitHub();
        $this->api->push(self::INSTALLATIONS)
            ->push(['total_count' => 4, 'repositories' => [$this->repo(), $this->repo(45, owner: 'team')]], 200, ['Link' => '<https://example.org/>; rel="next"'])
            ->push(['total_count' => 4, 'repositories' => [$this->repo(46, 'docs', 'alice', 'public'), ['permissions' => ['pull' => false]] + $this->repo(47)]]);
        $this->postJson($this->base.'/repositories', self::INSTALL)->assertOk()->assertJsonCount(2, 'repositories')
            ->assertJsonPath('repositories.0.visibility', 'private')->assertJsonPath('repositories.1.full_name', 'alice/docs')
            ->assertJsonPath('repositories.1.visibility', 'public')->assertDontSee('private-marker')->assertDontSee('user-token-marker');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/user/installations/10/repositories?per_page=100&page=2' && $r->hasHeader('Authorization', 'Bearer user-token-marker'));
        $this->access($this->repo(owner: 'team'));
        $this->postJson($this->base.'/repositories', ['installation_id' => 20])->assertJsonPath('repositories.0.owner', 'team');
    }

    public function test_branch_pagination_uses_local_urls_and_an_empty_list_is_valid(): void
    {
        $this->authorizeGitHub();
        $this->access()->push([['name' => 'trunk']], 200, ['Link' => '<https://example.org/private>; rel="next"'])->push([['name' => 'feature/x']]);
        $this->postJson($this->base.'/branches', self::REPO)->assertJsonPath('branches', ['trunk', 'feature/x'])
            ->assertJsonPath('repository.default_branch', 'trunk');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/alice/payment/branches?per_page=100&page=2');
        $this->access()->push([]);
        $this->postJson($this->base.'/branches', self::REPO)->assertOk()->assertJsonPath('branches', []);
    }

    public function test_user_project_and_session_isolation(): void
    {
        $this->authorizeGitHub();
        $owner = $this->project->owner;
        $other = $owner->projects()->create(['name' => 'Second', 'slug' => 'second']);
        $this->postJson("/projects/{$other->id}/github/repositories", self::INSTALL)->assertStatus(410);
        $this->actingAs(User::factory()->create())->postJson($this->base.'/repositories', self::INSTALL)->assertForbidden();
        $this->deleteJson($this->base.'/selection')->assertForbidden();
        $this->actingAs($owner)->withCookie(config('session.cookie'), str_repeat('a', 40))
            ->postJson($this->base.'/branches', self::REPO)->assertStatus(410);
        Http::assertSentCount(3);
    }

    public function test_cancellation_invalidates_the_grant_and_selection(): void
    {
        $this->authorizeGitHub();
        $this->choose();
        $this->access()->push(['name' => self::CHOICE['branch'], 'commit' => ['sha' => self::SHA]]);
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertOk();
        $this->deleteJson($this->base.'/selection')->assertNoContent();
        $this->assertFalse(Cache::has($this->key));
        $this->postJson($this->base.'/repositories', self::INSTALL)->assertStatus(410);
    }

    public function test_short_lived_tokens_expire_early(): void
    {
        $this->authorizeGitHub(20);
        $this->travel(21)->seconds();
        $this->postJson($this->base.'/repositories', self::INSTALL)->assertStatus(410);
        Http::assertSentCount(3);
    }

    public function test_unknown_installation_repository_and_extra_input_are_rejected(): void
    {
        $this->authorizeGitHub();
        $this->postJson($this->base.'/repositories', ['installation_id' => 999])->assertNotFound();
        $this->postJson($this->base.'/branches', self::REPO + ['owner' => 'other', 'name' => 'forged'])->assertUnprocessable();
        $this->postJson($this->base.'/confirm', self::CHOICE + ['sha' => self::SHA])->assertUnprocessable();
        $this->postJson($this->base.'/confirm', self::REPO + ['branch' => '../outside'])->assertUnprocessable();
        $this->postJson($this->base.'/branches', self::INSTALL + ['repository_id' => '44'])->assertUnprocessable();
        Http::assertSentCount(3);
        $this->access($this->repo(45));
        $this->postJson($this->base.'/branches', self::REPO)->assertNotFound();
        $this->access($this->repo(owner: 'team'));
        $this->postJson($this->base.'/branches', self::REPO)->assertNotFound();
        Http::assertSentCount(7);
    }

    public function test_recheck_rejects_revoked_repository_suspended_installation_and_missing_branch(): void
    {
        $this->authorizeGitHub();
        $this->choose();
        $this->postJson($this->base.'/confirm', self::REPO + ['branch' => 'not-listed'])->assertNotFound();
        $this->api->push(self::INSTALLATIONS)->push(['total_count' => 0, 'repositories' => []]);
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertNotFound();
        $this->api->push(['total_count' => 1, 'installations' => [self::USER + ['suspended_at' => 'today']]]);
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertNotFound();
        $this->access()->push('gone', 404);
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertNotFound();
        $this->access()->push(['name' => self::CHOICE['branch'], 'commit' => ['sha' => 'fake']]);
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertStatus(502);
        $this->assertArrayNotHasKey('selection', json_decode(Crypt::decryptString(Cache::get($this->key)), true));
    }

    public function test_connected_source_blocks_confirmation(): void
    {
        $this->authorizeGitHub();
        $this->choose();
        $source = $this->project->sources()->create(['type' => ProjectSourceType::LocalDirectory, 'name' => 'local']);
        $local = new LocalProjectSource(['path' => 'folder']);
        $local->project()->associate($this->project);
        $source->local()->save($local);
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertStatus(409);
        Http::assertSentCount(6);
    }

    public function test_branch_choice_cannot_be_reused_for_a_different_repository_or_installation(): void
    {
        $this->authorizeGitHub();
        $this->choose();
        $this->postJson($this->base.'/confirm', ['repository_id' => 45] + self::CHOICE)->assertNotFound();
        $this->postJson($this->base.'/confirm', ['installation_id' => 20] + self::CHOICE)->assertNotFound();
        Http::assertSentCount(6);
    }

    public function test_context_that_expires_during_github_requests_cannot_be_restored(): void
    {
        $this->authorizeGitHub(30);
        $this->access()->pushResponse(function () {
            $this->travel(31)->seconds();

            return Http::response([['name' => 'trunk']]);
        });
        $this->postJson($this->base.'/branches', self::REPO)->assertStatus(410);
        $this->assertFalse(Cache::has($this->key));
    }

    public function test_network_failure_is_recoverable_without_returning_private_data(): void
    {
        $this->authorizeGitHub();
        $this->api->push(self::INSTALLATIONS)->pushFailedConnection();
        $this->postJson($this->base.'/repositories', self::INSTALL)->assertStatus(502)->assertExactJson(['error' => 'github']);
        $this->access();
        $this->postJson($this->base.'/repositories', self::INSTALL)->assertOk();
    }

    public static function failures(): array
    {
        return [[401, 410], [403, 403], [429, 429], [500, 502], [302, 404], [200, 502]];
    }

    #[DataProvider('failures')]
    public function test_errors_are_sanitized(int $status, int $expected): void
    {
        $this->authorizeGitHub();
        $this->api->push(self::INSTALLATIONS)->push(['message' => 'private-marker'], $status, ['Location' => 'https://example.org']);
        $this->postJson($this->base.'/repositories', self::INSTALL)->assertStatus($expected)
            ->assertDontSee('private-marker')->assertDontSee('user-token-marker');
        if ($status === 401) {
            $this->assertFalse(Cache::has($this->key));
        }
        Http::assertSentCount(5);
    }
}
