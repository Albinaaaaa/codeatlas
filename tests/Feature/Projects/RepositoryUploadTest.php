<?php

namespace Tests\Feature\Projects;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\RefreshDatabase;
use Tests\TestCase;

class RepositoryUploadTest extends TestCase
{
    use RefreshDatabase;

    private string $url;

    private array $body;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('repository_uploads');
        $this->owner = User::factory()->create();
        $project = $this->owner->projects()->create(['name' => 'Import', 'slug' => 'import']);
        $this->actingAs($this->owner);
        $this->url = "/projects/$project->id/uploads";
        $this->body = ['request_key' => (string) Str::uuid(), 'folder' => 'Sample', 'manifest' => [
            $this->entry('src/One.php', 'one'), $this->entry('README.md', 'two'),
        ]];
    }

    private function entry(string $path, string $bytes): array
    {
        return ['path' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }

    private function createUpload(): string
    {
        return $this->url.'/'.$this->postJson($this->url, $this->body)->assertCreated()->json('id');
    }

    private function batch(string $url, array $bytes): TestResponse
    {
        $files = array_map(fn ($value) => UploadedFile::fake()->createWithContent('ignored.txt', $value), $bytes);

        return $this->post($url.'/files', ['files' => $files], ['Accept' => 'application/json']);
    }

    public function test_verified_batches_retries_and_readiness(): void
    {
        config(['codeatlas.local_source_enabled' => false]);
        $url = $this->createUpload();
        $this->postJson($this->url, $this->body)->assertOk()->assertJsonPath('id', (int) basename($url));
        $this->postJson($this->url, array_merge($this->body, ['folder' => 'changed']))->assertConflict();
        foreach (['ONE', 'long'] as $bad) {
            $this->batch($url, ['one', $bad])->assertUnprocessable();
            $this->getJson($url)->assertJsonPath('received', []);
        }
        $this->batch($url, ['one'])->assertOk()->assertJsonPath('received', [0]);
        $this->batch($url, ['one'])->assertOk()->assertJsonPath('received', [0]);
        $this->batch($url, ['ONE'])->assertUnprocessable();
        $this->batch($url, [2 => 'two'])->assertUnprocessable();
        $this->postJson($url.'/complete')->assertConflict();
        $this->batch($url, [1 => 'two'])->assertOk();
        $disk = Storage::disk('repository_uploads');
        $key = basename($url).'/0';
        $this->assertSame('one', $disk->get($key));
        $disk->put($key, 'bad');
        $this->postJson($url.'/complete')->assertConflict();
        $this->getJson($url)->assertJsonPath('state', 'open');
        $disk->put($key, 'one');
        $this->postJson($url.'/complete')->assertOk()->assertJsonPath('state', 'ready');
        $this->postJson($url.'/complete')->assertOk();
        $this->batch($url, ['one'])->assertConflict();
        foreach (['project_sources', 'project_revisions', 'index_runs'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        Queue::assertNothingPushed();
    }

    public function test_paths_policy_and_manifest_limits(): void
    {
        foreach (['../x', '/root', 'C:/dir', 'a\\b', 'a//b', './x', 'x ', 'a/NUL.txt', '.env.local',
            'src/id.pem', 'a/vendor/foo', 'node_modules/x', 'bootstrap/cache/file', 'SRC/Two.php', 'src', 'src/One.php'] as $path) {
            $body = $this->body;
            $body['manifest'][] = $this->entry($path, '');
            $this->postJson($this->url, $body)->assertUnprocessable();
        }
        $body = $this->body;
        $body['manifest'][0]['size'] = 524289;
        $this->postJson($this->url, $body)->assertUnprocessable();
        $body['manifest'] = array_fill(0, 513, $this->entry('a', ''));
        $this->postJson($this->url, $body)->assertUnprocessable();
        $body['manifest'] = [];
        for ($i = 0; $i < 33; $i++) {
            $body['manifest'][] = array_merge($this->entry("file$i", ''), ['size' => 524288]);
        }
        $this->postJson($this->url, $body)->assertUnprocessable();
        $this->assertDatabaseCount('repository_uploads', 0);
    }

    public function test_batch_limits_and_outstanding_quota(): void
    {
        $bytes = str_repeat('x', 400000);
        $this->body['manifest'] = [$this->entry('A', $bytes), $this->entry('B', $bytes)];
        $url = $this->createUpload();
        $this->batch($url, [$bytes, $bytes])->assertUnprocessable();
        $this->batch($url, array_fill(0, 9, 'x'))->assertUnprocessable();
        $this->getJson($url)->assertJsonPath('received', []);
        for ($i = 0; $i < 3; $i++) {
            $this->body['request_key'] = (string) Str::uuid();
            $this->createUpload();
        }
        $this->body['request_key'] = (string) Str::uuid();
        $this->postJson($this->url, $this->body)->assertTooManyRequests();
    }

    public function test_owner_and_project_scope(): void
    {
        $url = $this->createUpload();
        $other = $this->owner->projects()->create(['name' => 'Other', 'slug' => 'other']);
        $this->getJson("/projects/$other->id/uploads/".basename($url))->assertNotFound();
        $this->actingAs(User::factory()->create());
        $this->postJson($this->url, $this->body)->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->batch($url, ['one'])->assertForbidden();
        $this->postJson($url.'/complete')->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        auth()->logout();
        $this->postJson($this->url, $this->body)->assertUnauthorized();
    }

    public function test_cancel_and_expiry_only_remove_the_selected_staging(): void
    {
        $old = $this->createUpload();
        $this->batch($old, ['one'])->assertOk();
        $this->travel(25)->hours();
        $this->getJson($old)->assertGone();
        $this->batch($old, ['one'])->assertGone();
        $this->body['request_key'] = (string) Str::uuid();
        $new = $this->createUpload();
        $this->batch($new, ['one'])->assertOk();
        $disk = Storage::disk('repository_uploads');
        $snapshot = Storage::fake('repository_snapshots');
        $snapshot->put(basename($old).'/0', 'published');
        $this->artisan('repository-uploads:prune')->assertSuccessful();
        $disk->assertMissing(basename($old).'/0');
        $disk->assertExists(basename($new).'/0');
        $this->deleteJson($new)->assertNoContent();
        $this->getJson($new)->assertNotFound();
        $disk->assertMissing(basename($new).'/0');
        $snapshot->assertExists(basename($old).'/0');
    }
}
