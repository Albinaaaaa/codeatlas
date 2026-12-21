<?php

namespace Tests\Feature\Projects;

use App\Actions\Projects\RunProjectIndexingStage;
use App\AskCodeAtlas\GenerateRepositoryAnswer;
use App\CodeChunking\BuildRevisionChunks;
use App\Enums\ProjectSourceType;
use App\Jobs\AnswerRepositoryQuestionJob;
use App\Jobs\IndexProjectRevisionStageJob;
use App\Models\LocalProjectSource;
use App\Models\Project;
use App\Models\RepositoryQuestion;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ConfiguresGitHub;
use Tests\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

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
        $this->api = Http::fakeSequence('https://*github.com/*')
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

    private function confirmImport(string $sha = self::SHA): array
    {
        $this->choose();
        $this->access()->push(['name' => self::CHOICE['branch'], 'commit' => ['sha' => $sha]]);
        $this->postJson($this->base.'/confirm', self::CHOICE)->assertOk();

        return ['selection_id' => json_decode(Crypt::decryptString(Cache::get($this->key)), true)['version']];
    }

    private function archive(array $files, string $sha = self::SHA): string
    {
        $file = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        $zip->setArchiveComment($sha);
        $zip->addEmptyDir('alice-payment-1234');
        foreach ($files as $path => $content) {
            $name = 'alice-payment-1234/'.$path;
            $zip->addFromString($name, $content);
            if ($path === 'link') {
                $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0120777 << 16);
            }
        }
        $zip->close();
        $body = file_get_contents($file);
        unlink($file);

        return $body;
    }

    private function download(string $body, string $sha = self::SHA): void
    {
        $repo = $this->repo(name: 'moved');
        $this->access($repo)->push('', 302, ['Location' => "https://codeload.github.com/alice/moved/legacy.zip/$sha?token=url-marker"])->push($body);
        $this->access($repo);
    }

    private function prepareImport(): array
    {
        Queue::fake();
        config(['filesystems.disks.repository_snapshots.root' => Storage::fake('repository_snapshots')->path('')]);
        Storage::fake('repository_uploads');
        $this->authorizeGitHub();

        return $this->confirmImport();
    }

    public function test_pinned_archive_indexes_the_snapshot_and_answers_from_its_chunks(): void
    {
        $id = $this->prepareImport();
        $files = ['vendor/x.php' => 'excluded', '.env' => 'private', 'x.pem' => 'key', 'data.bin' => "x\0y", 'link' => '../../secret'];
        foreach (File::allFiles(base_path('tests/Fixtures/Repositories/laravel-orders')) as $file) {
            $files[str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname())] = $file->getContents();
        }
        $this->download($this->archive($files));
        $this->postJson($this->base.'/import', $id)->assertNoContent();
        $this->assertFalse(Cache::has($this->key));
        $this->assertSame([], Storage::disk('repository_uploads')->allDirectories());
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.github.com/repos/alice/moved/zipball/'.self::SHA && $r->hasHeader('Authorization', 'Bearer user-token-marker'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://codeload.github.com/') && ! $r->hasHeader('Authorization'));
        $this->postJson($this->base.'/import', $id)->assertConflict();
        $this->assertDatabaseCount('repository_uploads', 0);
        $revision = $this->project->revisions()->sole()->id;
        $this->get(route('projects.show', $this->project))->assertDontSee('user-token-marker')->assertDontSee('url-marker')
            ->assertInertia(fn (Assert $page) => $page->where('project.source.full_name', 'alice/moved')->where('project.source.sha', self::SHA)->where('project.source.excluded', 5)->where('project.source.revision_id', $revision));
        Queue::assertPushed(IndexProjectRevisionStageJob::class, 1);
        for ($i = 0; $i < 8; $i++) {
            $job = Queue::pushed(IndexProjectRevisionStageJob::class)->values()[$i];
            $this->assertStringNotContainsString('user-token-marker', serialize($job));
            $job->handle(app(RunProjectIndexingStage::class));
        }
        $this->assertDatabaseHas('laravel_routes', ['project_revision_id' => $revision, 'name' => 'orders.index']);
        $this->assertDatabaseHas('laravel_models', ['project_revision_id' => $revision, 'table_name' => 'orders']);
        Http::fake([
            '*/api/show' => Http::response(['template' => '{{ .Prompt }}', 'model_info' => ['qwen2.context_length' => 8192], 'capabilities' => ['completion']]),
            '*/api/generate' => Http::response(['model' => 'qwen2.5-coder:1.5b', 'done' => true, 'done_reason' => 'stop', 'response' => 'GET /orders.']),
        ]);
        $publicId = $this->postJson(route('projects.ask.store', $this->project), [
            'revision_id' => $revision, 'question' => 'Which route lists orders?', 'model' => 'qwen2.5-coder:1.5b', 'idempotency_key' => (string) Str::uuid(),
        ])->assertAccepted()->json('id');
        $question = RepositoryQuestion::where('public_id', $publicId)->sole();
        (new AnswerRepositoryQuestionJob($question->id))->handle(app(BuildRevisionChunks::class), app(GenerateRepositoryAnswer::class));
        $this->assertContains('routes/web.php', array_column($question->refresh()->source_chunks, 'path'));
    }

    public function test_reconnect_reuses_content_and_preserves_both_commits(): void
    {
        $id = $this->prepareImport();
        $this->download($this->archive(['a.txt' => 'a', 'b.txt' => 'b']));
        $this->postJson($this->base.'/import', $id)->assertNoContent();
        $run = $this->project->indexRuns()->sole();
        for ($i = 0; $i < 8; $i++) {
            $job = Queue::pushed(IndexProjectRevisionStageJob::class)->values()[$i];
            $job->handle(app(RunProjectIndexingStage::class));
            if ($i === 0) {
                $job->handle(app(RunProjectIndexingStage::class));
                Queue::assertPushed(IndexProjectRevisionStageJob::class, 2);
            }
        }
        $this->deleteJson($this->base.'/source/'.$run->id)->assertNoContent();
        $this->assertFalse($this->project->connectedSources()->exists());
        $this->project->profile()->firstOrFail()->update(['metadata' => ['project_revision_id' => $run->project_revision_id + 1]]);
        $sha = str_repeat('b', 40);
        $response = $this->post($this->base.'/authorize')->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->api->push(['access_token' => 'user-token-marker', 'expires_in' => 3600])->push(['id' => 75, 'login' => 'alice'])->push(self::INSTALLATIONS);
        $this->get(route('github.callback', ['state' => $params['state'], 'code' => 'new']))->assertRedirectToRoute('projects.show', $this->project);
        $next = $this->confirmImport($sha);
        $this->download($this->archive(['b.txt' => 'b', '.env' => 'ignore', 'a.txt' => 'a'], $sha), $sha);
        $this->postJson($this->base.'/import', $next)->assertNoContent();
        $revision = $this->project->revisions()->sole();
        $this->assertSame(self::SHA, $revision->commit_hash);
        $this->assertCount(2, $revision->metadata['github_imports']);
        $this->assertSame($sha, $this->project->githubSource()->metadata['sha']);
        $this->assertDatabaseCount('index_runs', 1);
        $this->assertSame($revision->id, $this->project->profile()->firstOrFail()->metadata['project_revision_id']);
        Queue::assertPushed(IndexProjectRevisionStageJob::class, 8);
    }

    public function test_only_current_owner_and_live_selection_can_publish(): void
    {
        $id = $this->prepareImport();
        $owner = $this->project->owner;
        $other = $owner->projects()->create(['name' => 'Another', 'slug' => 'another']);
        $this->postJson("/projects/{$other->id}/github/import", $id)->assertStatus(410);
        $this->actingAs(User::factory()->create())->postJson($this->base.'/import', $id)->assertForbidden();
        $this->actingAs($owner)->postJson($this->base.'/import', $id + ['sha' => self::SHA])->assertUnprocessable();
        $this->postJson($this->base.'/import', ['selection_id' => str_repeat('a', 32)])->assertStatus(410);
        $lock = Cache::lock('github:import:'.$this->project->id, 90);
        $lock->get();
        $this->postJson($this->base.'/import', $id)->assertConflict();
        $lock->release();
        $this->deleteJson($this->base.'/selection')->assertNoContent();
        $this->travel(61)->seconds();
        $this->postJson($this->base.'/import', $id)->assertStatus(410);
        Queue::assertNothingPushed();
    }

    public function test_untrusted_redirects_and_removed_permissions_do_not_publish(): void
    {
        $id = $this->prepareImport();
        foreach (['https://codeload.github.com.example.org', 'http://codeload.github.com', 'https://user@codeload.github.com', 'https://codeload.github.com:8443'] as $host) {
            $this->access()->push('', 302, ['Location' => $host.'/alice/payment/zip/'.self::SHA.'?token=url-marker']);
            $this->postJson($this->base.'/import', $id)->assertStatus(502)->assertDontSee('url-marker');
        }
        $this->api->push(self::INSTALLATIONS)->push(['total_count' => 0, 'repositories' => []]);
        $this->postJson($this->base.'/import', $id)->assertNotFound();
        $this->assertDatabaseCount('project_sources', 0);
        Queue::assertNothingPushed();
    }

    public static function invalidArchives(): iterable
    {
        yield 'traversal' => [['../x' => 'x'], [], 422];
        yield 'absolute' => [['/x' => 'x'], [], 422];
        yield 'backslash' => [['a\\b' => 'x'], [], 422];
        yield 'case collision' => [['a' => 'x', 'A' => 'y'], [], 422];
        yield 'conflict' => [['a' => 'x', 'a/b' => 'y'], [], 422];
        yield 'no files' => [['.env' => 'x'], [], 422];
        yield 'compressed' => [['a' => 'ok'], ['archive_bytes' => 3], 413];
        yield 'expanded' => [['.env' => 'hidden', 'b' => 'x'], ['expanded_bytes' => 3], 413];
        yield 'entries' => [['.env' => 'x', 'b' => 'x'], ['entries' => 2], 413];
        yield 'path' => [['long' => 'x'], ['path_bytes' => 2], 413];
        yield 'disk' => [['a' => str_repeat('x', 5000)], ['temporary_bytes' => 1000], 413];
        yield 'file' => [['a' => str_repeat('a', 524289)], [], 413];
        yield 'corrupt' => [null, [], 422];
    }

    #[DataProvider('invalidArchives')]
    public function test_rejected_archives_leave_no_partial_publication(?array $files, array $limits, int $status): void
    {
        $id = $this->prepareImport();
        foreach ($limits as $key => $value) {
            config(["codeatlas.github_import.$key" => $value]);
        }
        $this->download($files === null ? 'invalid' : $this->archive($files));
        $this->postJson($this->base.'/import', $id)->assertStatus($status)->assertDontSee('user-token-marker');
        $this->assertSame([], Storage::disk('repository_uploads')->allDirectories());
        $this->assertDatabaseCount('project_sources', 0);
        $this->assertDatabaseCount('project_revisions', 0);
        Queue::assertNothingPushed();
    }

    public function test_import_retry_after_api_error_and_invalidation_on_revocation(): void
    {
        $id = $this->prepareImport();
        foreach ([403, 429, 500, 401] as $status) {
            $this->access()->push('url-marker', $status);
            $this->postJson($this->base.'/import', $id)->assertStatus(match ($status) {
                401 => 410,500 => 502,default => $status
            })->assertDontSee('url-marker');
        }
        $this->assertFalse(Cache::has($this->key));
        $this->assertDatabaseCount('project_sources', 0);
        Queue::assertNothingPushed();
    }

    public function test_revocation_after_download_or_expired_grant_prevents_publication(): void
    {
        $id = $this->prepareImport();
        $this->access()->push('', 302, ['Location' => 'https://codeload.github.com/alice/payment/zip/'.self::SHA])
            ->push($this->archive(['file' => 'code']))->push(['total_count' => 0, 'installations' => []]);
        $this->postJson($this->base.'/import', $id)->assertNotFound();
        $this->travel(601)->seconds();
        $this->postJson($this->base.'/import', $id)->assertStatus(410);
        $this->assertSame([], Storage::disk('repository_uploads')->allDirectories());
        $this->assertDatabaseCount('project_sources', 0);
        Queue::assertNothingPushed();
    }

    public function test_unavailable_storage_rolls_back_and_retry_publishes_once(): void
    {
        $id = $this->prepareImport();
        $root = config('filesystems.disks.repository_snapshots.root');
        config(['filesystems.disks.repository_snapshots.root' => '']);
        $this->download($this->archive(['a' => 'code']));
        $this->postJson($this->base.'/import', $id)->assertStatus(502);
        $this->assertDatabaseCount('project_sources', 0);
        Queue::assertNothingPushed();
        config(['filesystems.disks.repository_snapshots.root' => $root]);
        $this->download($this->archive(['a' => 'code']));
        $this->postJson($this->base.'/import', $id)->assertNoContent();
        Queue::assertPushed(IndexProjectRevisionStageJob::class, 1);
        $job = Queue::pushed(IndexProjectRevisionStageJob::class)->sole();
        Storage::disk('repository_snapshots')->deleteDirectory('projects');
        try {
            $job->handle(app(RunProjectIndexingStage::class));
            $this->fail('Missing snapshot must fail indexing');
        } catch (\RuntimeException $e) {
            $this->assertSame('Indexing stage failed.', $e->getMessage());
        }
        $this->assertDatabaseHas('index_runs', ['id' => $job->indexRunId, 'status' => 'failed']);
    }

    public function test_explicit_deadline_and_network_failure_preserve_selection(): void
    {
        $id = $this->prepareImport();
        config(['codeatlas.github_import.seconds' => 0]);
        $this->postJson($this->base.'/import', $id)->assertStatus(504);
        config(['codeatlas.github_import.seconds' => 45]);
        $this->access()->pushFailedConnection();
        $this->postJson($this->base.'/import', $id)->assertStatus(502)->assertDontSee('url-marker');
        $this->assertTrue(Cache::has($this->key));
        $this->assertSame([], Storage::disk('repository_uploads')->allDirectories());
        Queue::assertNothingPushed();
    }

    private function connectedForSync(): void
    {
        $selection = $this->prepareImport();
        $this->download($this->archive(['a.txt' => 'original']));
        $this->postJson($this->base.'/import', $selection)->assertNoContent();
        $this->finishIndexing($this->project->indexRuns()->sole()->id);
    }

    private function finishIndexing(int $id): void
    {
        for ($i = 0; $i < 8; $i++) {
            Queue::pushed(IndexProjectRevisionStageJob::class)->where('indexRunId', $id)->values()[$i]->handle(app(RunProjectIndexingStage::class));
        }
    }

    private function grantSync(): void
    {
        $auth = $this->post($this->base.'/sync/authorize')->assertRedirect();
        parse_str(parse_url($auth->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->api->push(['access_token' => 'sync-marker', 'expires_in' => 3600])->push(['id' => 75, 'login' => 'alice'])->push(self::INSTALLATIONS);
        $this->get(route('github.callback', ['state' => $params['state'], 'code' => 'temporary']))->assertRedirectToRoute('projects.show', $this->project);
    }

    private function queueBranchHead(string $sha): void
    {
        $this->access($this->repo(name: 'renamed'))->push(['name' => self::CHOICE['branch'], 'commit' => ['sha' => $sha]]);
    }

    public function test_sync_checks_head_and_reuses_historical_content_without_duplicate_indexing(): void
    {
        $this->connectedForSync();
        $source = $this->project->githubSource();
        $original = $this->project->pinnedRevisionId();
        $this->postJson($this->base.'/sync')->assertStatus(410);
        $this->grantSync();
        $this->queueBranchHead(self::SHA);
        $this->postJson($this->base.'/sync')->assertOk()->assertJsonPath('status', 'up_to_date');
        $this->assertNotNull($source->refresh()->metadata['checked_at']);
        $this->assertSame('alice/renamed', $source->metadata['full_name']);
        $second = str_repeat('b', 40);
        $third = str_repeat('c', 40);
        foreach ([[$second, 'original', 'reused'], [$third, 'updated', 'updated'], [self::SHA, 'original', 'reused']] as [$sha,$text,$status]) {
            $this->queueBranchHead($sha);
            $this->api->push('', 302, ['Location' => "https://codeload.github.com/alice/renamed/zip/$sha"])->push($this->archive(['a.txt' => $text, '.env' => $sha], $sha));
            $this->access($this->repo(name: 'renamed'));
            $this->postJson($this->base.'/sync')->assertOk()->assertJsonPath('status', $status)->assertJsonPath('sha', $sha)->assertDontSee('sync-marker');
            $this->assertSame($sha, $source->refresh()->metadata['sha']);
            if ($status === 'updated') {
                $this->finishIndexing($source->metadata['run_id']);
            }
            Http::assertSent(fn (Request $r) => $r->url() === "https://api.github.com/repos/alice/renamed/zipball/$sha" && $r->hasHeader('Authorization', 'Bearer sync-marker'));
            $this->travel(61)->seconds();
        }
        $this->assertSame($original, $this->project->pinnedRevisionId());
        $this->assertSame($original, $this->project->profile()->firstOrFail()->metadata['project_revision_id']);
        $this->assertCount(2, $this->project->revisions()->findOrFail($original)->metadata['github_imports']);
        $this->assertDatabaseCount('project_sources', 1);
        $this->assertDatabaseCount('index_runs', 2);
    }

    public function test_connection_replaced_during_sync_cannot_publish_the_download(): void
    {
        $this->connectedForSync();
        $this->grantSync();
        $source = $this->project->githubSource();
        $original = $source->metadata;
        $sha = str_repeat('c', 40);
        $this->queueBranchHead($sha);
        $this->api->push('', 302, ['Location' => "https://codeload.github.com/alice/renamed/zip/$sha"])
            ->pushResponse(function () use ($source, $original, $sha) {
                $source->update(['metadata' => ['generation' => 'replacement'] + $original]);

                return Http::response($this->archive(['a.txt' => 'changed'], $sha));
            });
        $this->access($this->repo(name: 'renamed'));
        $this->postJson($this->base.'/sync')->assertConflict();
        $this->assertSame($original['sha'], $source->refresh()->metadata['sha']);
        $this->assertDatabaseCount('project_revisions', 1);
        $this->assertDatabaseCount('index_runs', 1);
        $this->assertSame([], Storage::disk('repository_uploads')->allDirectories());
        $this->postJson($this->base.'/sync')->assertStatus(410);
    }

    public function test_sync_rejects_tampering_expiration_and_stale_connection(): void
    {
        $this->connectedForSync();
        $this->grantSync();
        $this->postJson($this->base.'/sync', ['repository_id' => 10])->assertUnprocessable();
        $owner = $this->project->owner;
        $this->actingAs(User::factory()->create())->postJson($this->base.'/sync')->assertForbidden();
        $this->actingAs($owner);
        $before = $this->project->githubSource()->metadata;
        $this->access()->pushStatus(404);
        $this->postJson($this->base.'/sync')->assertNotFound();
        $this->assertSame($before, $this->project->githubSource()->metadata);
        $this->api->pushStatus(401);
        $this->postJson($this->base.'/sync')->assertStatus(410);
        $this->assertFalse(Cache::has($this->key));
        $this->grantSync();
        $this->travel(601)->seconds();
        $this->postJson($this->base.'/sync')->assertStatus(410);
        $this->grantSync();
        $this->deleteJson($this->base.'/source/'.$before['run_id'])->assertNoContent();
        $this->postJson($this->base.'/branches', self::REPO)->assertStatus(410);
        $this->postJson($this->base.'/sync')->assertConflict();
    }

    public function test_github_indexing_retry_uses_the_snapshot_and_blocks_sync_during_recovery(): void
    {
        $selection = $this->prepareImport();
        $this->download($this->archive(['a.txt' => 'original']));
        $this->postJson($this->base.'/import', $selection)->assertNoContent();
        $this->grantSync();
        $source = $this->project->githubSource();
        $old = $this->project->indexRuns()->sole();
        Queue::pushed(IndexProjectRevisionStageJob::class)->sole()->failed();
        $this->assertSame('failed', $old->refresh()->status);
        $url = route('projects.indexing.retry', $this->project);
        $body = ['revision_id' => $old->project_revision_id, 'run_id' => $old->id];
        $httpCount = Http::recorded()->count();
        $lock = Cache::lock("github:import:{$this->project->id}", 90);
        $this->assertTrue($lock->get());
        $this->postJson($url, $body)->assertConflict()->assertJsonPath('state', 'busy');
        $lock->release();
        $this->postJson($url, $body)->assertAccepted()->assertJsonPath('state', 'accepted');
        Http::assertSentCount($httpCount);
        $active = $source->refresh()->metadata;
        $this->assertSame(self::SHA, $active['sha']);
        $this->assertSame($old->project_revision_id, $active['revision_id']);
        $this->assertNotSame($old->id, $active['run_id']);
        $this->postJson($url, $body)->assertConflict()->assertJsonPath('state', 'running');
        $this->queueBranchHead(str_repeat('b', 40));
        $this->postJson($this->base.'/sync')->assertConflict();
        $this->finishIndexing($active['run_id']);
        $this->assertDatabaseHas('index_runs', ['id' => $active['run_id'], 'status' => 'completed']);
        $this->assertDatabaseHas('index_runs', ['id' => $old->id, 'status' => 'failed']);
        $this->assertDatabaseCount('project_sources', 1);
        $this->assertDatabaseCount('project_revisions', 1);
    }
}
