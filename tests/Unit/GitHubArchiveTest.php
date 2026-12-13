<?php

namespace Tests\Unit;

use App\GitHub\GitHubArchive;
use App\Models\Project;
use App\ProjectSources\UploadManifest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class GitHubArchiveTest extends TestCase
{
    public function test_pruning_only_removes_abandoned_github_directories(): void
    {
        $disk = Storage::fake('repository_uploads');
        $old = 'github-'.str_repeat('a', 32);
        $recent = 'github-'.str_repeat('b', 32);
        foreach ([$old, $recent, '123', 'github-other'] as $dir) {
            $disk->put($dir.'/source.zip', 'archive');
            if ($dir !== $recent) {
                touch($disk->path($dir), time() - 7200);
            }
        }
        app(GitHubArchive::class)->prune();
        $disk->assertMissing($old);
        $disk->assertExists([$recent.'/source.zip', '123/source.zip', 'github-other/source.zip']);
    }

    public function test_a_second_redirect_is_never_followed(): void
    {
        $disk = Storage::fake('repository_uploads');
        $sha = str_repeat('a', 40);
        Http::preventStrayRequests();
        Http::fakeSequence()
            ->push('', 302, ['Location' => "https://codeload.github.com/team/demo/zip/{$sha}"])
            ->push('', 302, ['Location' => 'https://example.org/private-marker']);
        try {
            app(GitHubArchive::class)->stage(new Project, 'token-marker', 'team/demo', $sha, microtime(true) + 10, fn () => $this->fail());
            $this->fail('A redirect chain cannot publish');
        } catch (RuntimeException $e) {
            $this->assertSame(302, $e->getCode());
            $this->assertSame('Archive unavailable.', $e->getMessage());
        }
        Http::assertSentCount(2);
        $this->assertSame([], $disk->allDirectories());
    }

    public function test_explicit_directories_can_follow_children_but_duplicate_files_are_rejected(): void
    {
        $paths = [];
        UploadManifest::registerPath('app/Model.php', false, $paths);
        UploadManifest::registerPath('app', true, $paths);
        $this->expectException(ValidationException::class);
        UploadManifest::registerPath('app/Model.php', false, $paths);
    }
}
