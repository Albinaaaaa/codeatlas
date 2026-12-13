<?php

namespace Tests\Feature\Projects;

use App\Enums\ProjectSourceType;
use App\Models\LocalProjectSource;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ConfiguresGitHub;
use Tests\RefreshDatabase;
use Tests\TestCase;

class GitHubAuthorizationTest extends TestCase
{
    use ConfiguresGitHub, RefreshDatabase;

    private function project(): Project
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return $user->projects()->create(['name' => 'Test', 'slug' => 'test']);
    }

    private function start(Project $project): array
    {
        $response = $this->post(route('projects.github.start', $project))->assertRedirect();
        $this->withCookie(config('session.cookie'), session()->getId());
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $url);
        $this->assertStringNotContainsString('secret-marker', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame(route('github.callback'), $params['redirect_uri']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $params['state']);

        return $params;
    }

    public function test_only_verified_installations_are_returned_and_callback_cannot_be_replayed(): void
    {
        $project = $this->project();
        $params = $this->start($project);
        $personal = ['id' => 1, 'app_id' => 123, 'account' => ['login' => 'alice', 'type' => 'User', 'email' => 'private-marker']];
        $org = ['id' => 2, 'app_id' => 123, 'account' => ['login' => 'atlas', 'type' => 'Organization']];
        Http::fake([
            'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'user-marker', 'refresh_token' => 'refresh-marker']),
            'https://api.github.com/user' => Http::response(['id' => 71, 'login' => 'alice', 'email' => 'private-marker']),
            'https://api.github.com/user/installations?per_page=100&page=1' => Http::response(['total_count' => 4, 'installations' => [$personal, $org + ['suspended_at' => 'today']]], 200, ['Link' => '<https://example.org/>; rel="next"']),
            'https://api.github.com/user/installations?per_page=100&page=2' => Http::response(['total_count' => 4, 'installations' => [$org, ['id' => 99, 'app_id' => 456] + $personal]]),
        ]);
        $callback = route('github.callback', ['state' => $params['state'], 'code' => 'code-marker', 'installation_id' => 99]);
        $this->get($callback)->assertRedirectToRoute('projects.show', $project)->assertHeader('Referrer-Policy', 'no-referrer');
        $response = $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page
            ->where('github.open', true)->where('github.result.login', 'alice')
            ->where('github.result.installations', [
                ['id' => 1, 'login' => 'alice', 'type' => 'User'],
                ['id' => 2, 'login' => 'atlas', 'type' => 'Organization'],
            ])->where('project.status', 'not_connected'));
        foreach (['user-marker', 'secret-marker', 'private-marker', 'refresh-marker', 'code-marker', $this->path] as $value) {
            $response->assertDontSee($value);
        }
        Http::assertSent(function (Request $request) use ($params) {
            if ($request->method() !== 'POST') {
                return false;
            }
            $this->assertSame('secret-marker', $request['client_secret']);
            $this->assertSame('code-marker', $request['code']);
            $this->assertSame($params['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '='));

            return true;
        });
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === 'GET') {
                $this->assertTrue($request->hasHeader('Authorization', 'Bearer user-marker'));
            }
        }
        $this->get($callback)->assertRedirectToRoute('projects.index')->assertSessionHas('github_invalid');
        Http::assertSentCount(4);
        $this->assertDatabaseCount('project_sources', 0);
        $this->assertDatabaseCount('project_revisions', 0);
        $this->actingAs(User::factory()->create())->get(route('projects.show', $project))->assertForbidden();
        $this->actingAs($project->owner);
        $this->travel(11)->minutes();
        $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page->where('github.result', null));
    }

    public function test_state_is_bound_to_user_and_session_and_expires(): void
    {
        $project = $this->project();
        $state = $this->start($project)['state'];
        $callback = route('github.callback', ['state' => $state, 'code' => 'code']);
        $this->actingAs(User::factory()->create())->post(route('projects.github.start', $project))->assertForbidden();
        $this->get($callback)->assertRedirectToRoute('projects.index');
        $this->actingAs($project->owner);
        $this->get(route('github.callback', ['state' => 'invalid', 'code' => 'code']))->assertRedirectToRoute('projects.index');
        $this->travel(11)->minutes();
        $this->get($callback)->assertRedirectToRoute('projects.index');
        $state = $this->start($project)['state'];
        $this->withCookie(config('session.cookie'), str_repeat('a', 40));
        $this->get(route('github.callback', ['state' => $state, 'code' => 'code']))->assertRedirectToRoute('projects.index');
        Http::assertNothingSent();
    }

    public function test_inertia_redirect_and_rejected_code_exchange_consume_state(): void
    {
        $project = $this->project();
        $response = $this->post(route('projects.github.start', $project), [], ['X-Inertia' => 'true'])
            ->assertStatus(409);
        $this->withCookie(config('session.cookie'), session()->getId());
        $url = $response->headers->get('X-Inertia-Location');
        $this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        Http::fake(['https://github.com/login/oauth/access_token' => Http::response([
            'error' => 'bad_verification_code', 'error_description' => 'private-marker',
        ])]);
        $callback = route('github.callback', ['state' => $params['state'], 'code' => 'invalid']);
        $this->get($callback)->assertRedirectToRoute('projects.show', $project);
        $this->get(route('projects.show', $project))->assertDontSee('private-marker')
            ->assertInertia(fn (Assert $page) => $page->where('github.result.error', 'failed'));
        $this->get($callback)->assertRedirectToRoute('projects.index');
        Http::assertSentCount(1);
    }

    public function test_connected_source_blocks_start_and_callback(): void
    {
        $project = $this->project();
        $state = $this->start($project)['state'];
        $source = $project->sources()->create(['type' => ProjectSourceType::LocalDirectory, 'name' => 'local']);
        $local = new LocalProjectSource(['path' => 'folder']);
        $local->project()->associate($project);
        $source->local()->save($local);
        $this->get(route('github.callback', ['state' => $state, 'code' => 'code']))->assertRedirectToRoute('projects.index');
        $this->post(route('projects.github.start', $project))->assertRedirectToRoute('projects.show', $project);
        Http::assertNothingSent();
    }

    public function test_denial_and_missing_configuration_do_not_contact_github(): void
    {
        $project = $this->project();
        $state = $this->start($project)['state'];
        $this->get(route('github.callback', ['state' => $state, 'error' => 'access_denied']))->assertRedirectToRoute('projects.show', $project);
        $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page->where('github.result.error', 'denied'));
        config(['services.github.client_secret' => null]);
        $this->post(route('projects.github.start', $project))->assertRedirectToRoute('projects.show', $project);
        $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page->where('github.start', null)->where('github.result', null));
        Http::assertNothingSent();
    }

    public function test_empty_installations_offer_installation_link(): void
    {
        $project = $this->project();
        Http::fakeSequence()->push(['access_token' => 'temporary'])->push(['id' => 71, 'login' => 'alice'])->push(['total_count' => 0, 'installations' => []]);
        $this->get(route('github.callback', ['state' => $this->start($project)['state'], 'code' => 'code']))->assertRedirectToRoute('projects.show', $project);
        $this->get(route('projects.show', $project))->assertInertia(fn (Assert $page) => $page
            ->where('github.install', 'https://github.com/apps/atlas-test/installations/new')->where('github.result.installations', []));
    }

    public static function failures(): array
    {
        return [[401, 'failed'], [429, 'limited'], [500, 'failed'], [302, 'failed'], [0, 'failed']];
    }

    #[DataProvider('failures')]
    public function test_api_failure_is_sanitized(int $status, string $error): void
    {
        $project = $this->project();
        Http::fake([
            'https://github.com/login/oauth/access_token' => Http::response(['access_token' => 'token-marker']),
            'https://api.github.com/user' => $status ? Http::response('private-marker', $status, ['Location' => 'https://example.org']) : Http::failedConnection(),
        ]);
        $this->get(route('github.callback', ['state' => $this->start($project)['state'], 'code' => 'code']))->assertRedirectToRoute('projects.show', $project);
        $this->get(route('projects.show', $project))->assertDontSee('private-marker')->assertDontSee('token-marker')
            ->assertInertia(fn (Assert $page) => $page->where('github.result.error', $error));
        Http::assertSentCount(2);
    }
}
