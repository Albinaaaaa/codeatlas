<?php

namespace Tests\Feature\RepositoryAnalysis;

use App\CodeChunking\BuildRevisionChunks;
use App\CodeChunking\ChunkingProfile;
use App\CodeChunking\PhpCodeChunker;
use App\CodeChunking\ProductSourceChunker;
use App\CodeRetrieval\ProductKeywordRetrieval;
use App\ContextBuilding\BuildContext;
use App\ContextBuilding\ContextProfile;
use App\Models\CodeChunk;
use App\Models\IndexRun;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Models\User;
use App\PhpAnalysis\PhpRevisionAnalyzer;
use App\RepositoryScanning\RepositoryInventoryScanner;
use App\RepositoryScanning\ResolvedRepositorySnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\RefreshDatabase;
use Tests\TestCase;

class CodeChunkingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('repository_snapshots');
    }

    public function test_chunks_cover_class_methods_functions_and_file_code_exactly_once(): void
    {
        $content = (string) file_get_contents(base_path('tests/Fixtures/CodeChunking/Example.php'));
        [$revision] = $this->indexed(['src/Example.php' => $content, 'README.md' => 'Not PHP']);
        $this->artisan('thesis:build-chunks', ['revisionId' => $revision->id])
            ->expectsOutputToContain('1 PHP files; 7 chunks (7 created, 0 updated)')->assertSuccessful();
        $chunks = CodeChunk::query()->orderBy('chunk_index')->get();
        $this->assertSame([
            ['file', 1, 4], ['class', 5, 8], ['method', 9, 12],
            ['class', 13, 13], ['file', 14, 14], ['function', 15, 18], ['file', 19, 20],
        ], $chunks->map(fn (CodeChunk $chunk): array => [$chunk->metadata['kind'], $chunk->start_line, $chunk->end_line])->all());
        $this->assertSame($content, $chunks->pluck('content')->implode(''));
        foreach ($chunks as $chunk) {
            $this->assertSame('src/Example.php', $chunk->metadata['path']);
            $this->assertSame(hash('sha256', $content), $chunk->metadata['file_hash']);
            $this->assertSame(hash('sha256', $chunk->content), $chunk->metadata['content_hash']);
            $this->assertSame(PhpCodeChunker::VERSION, $chunk->metadata['algorithm_version']);
            $this->assertSame($revision->id, $chunk->revision->id);
            $this->assertSame('src/Example.php', $chunk->codeFile->path);
        }
        $this->assertSame('Fixtures\Chunks\Greeter::greet', $chunks[2]->codeSymbol->qualified_name);
        $this->assertSame('Fixtures\Chunks\answer', $chunks[5]->metadata['symbol_name']);
    }

    public function test_repeated_execution_is_idempotent_and_symbol_ids_do_not_define_identity(): void
    {
        [$revision, $root] = $this->indexed(['Example.php' => (string) file_get_contents(base_path('tests/Fixtures/CodeChunking/Example.php'))]);
        $builder = app(BuildRevisionChunks::class);
        $builder->handle($revision->id);
        $before = CodeChunk::query()->orderBy('chunk_index')->get()->toArray();
        $this->travel(1)->minutes();
        $this->assertSame(['files' => 1, 'chunks' => 7, 'created' => 0, 'updated' => 0], $builder->handle($revision->id));
        $this->assertSame($before, CodeChunk::query()->orderBy('chunk_index')->get()->toArray());
        $ids = array_column(array_column($before, 'metadata'), 'stable_id');
        $symbolIds = DB::table('code_symbols')->where('project_revision_id', $revision->id)->pluck('id')->all();
        DB::table('code_symbols')->where('project_revision_id', $revision->id)->delete();
        app(PhpRevisionAnalyzer::class)->analyze($revision, $root);
        $this->assertNotSame($symbolIds, DB::table('code_symbols')->where('project_revision_id', $revision->id)->pluck('id')->all());
        $builder->handle($revision->id);
        $this->assertSame($ids, CodeChunk::query()->orderBy('chunk_index')->get()->pluck('metadata.stable_id')->all());
    }

    public function test_oversized_methods_and_line_endings_preserve_source_without_overlap(): void
    {
        $content = "<?php\r\nclass Large\r\n{\r\n    public function run(): void\r\n    {\r\n"
            .str_repeat("        // deterministic body\r\n", 245)."    }\r\n}";
        [$revision] = $this->indexed(['Large.php' => $content, 'Empty.php' => '', 'SameLine.php' => '<?php class A { public function a() {} public function b() {} }']);
        app(BuildRevisionChunks::class)->handle($revision->id);
        $chunks = CodeChunk::query()->whereHas('codeFile', fn ($query) => $query->where('path', 'Large.php'))->orderBy('chunk_index')->get();
        $this->assertSame($content, $chunks->pluck('content')->implode(''));
        $next = 1;
        foreach ($chunks as $chunk) {
            $this->assertSame($next, $chunk->start_line);
            $this->assertLessThanOrEqual(120, $chunk->end_line - $chunk->start_line + 1);
            $next = $chunk->end_line + 1;
        }
        $this->assertCount(3, $chunks->filter(fn (CodeChunk $chunk): bool => $chunk->metadata['kind'] === 'method'));
        $this->assertSame(0, CodeChunk::query()->whereHas('codeFile', fn ($q) => $q->where('path', 'Empty.php'))->count());
        $sameLine = CodeChunk::query()->whereHas('codeFile', fn ($q) => $q->where('path', 'SameLine.php'))->get();
        $this->assertCount(1, $sameLine);
        $this->assertSame('<?php class A { public function a() {} public function b() {} }', $sameLine->sole()->content);
    }

    public function test_prepared_chunks_skip_generation_queries_and_preserve_evidence_and_prompt(): void
    {
        [$revision] = $this->indexed(['Example.php' => (string) file_get_contents(base_path('tests/Fixtures/CodeChunking/Example.php'))]);
        $revision->update(['metadata' => [...$revision->metadata, 'unrelated' => ['keep' => true]]]);
        $builder = app(BuildRevisionChunks::class);
        DB::enableQueryLog();
        try {
            $first = $builder->ensurePrepared($revision->id);
            $firstQueries = array_column(DB::getQueryLog(), 'query');
            $context = app(BuildContext::class)->build($revision->id, 'What does greet do?', 'keyword', 'qwen2.5-coder:7b');
            DB::flushQueryLog();
            $repeat = $builder->ensurePrepared($revision->id);
            $repeatQueries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame(['files' => 1, 'chunks' => 7, 'created' => 7, 'updated' => 0, 'reused' => false], $first);
        $this->assertSame(['files' => 1, 'chunks' => 7, 'created' => 0, 'updated' => 0, 'reused' => true], $repeat);
        $this->assertCount(1, array_filter($firstQueries, fn (string $sql): bool => str_contains($sql, 'from "code_symbols"')));
        $this->assertCount(0, array_filter($repeatQueries, fn (string $sql): bool => str_contains($sql, '"code_symbols"')
            || preg_match('/^(insert into|update|delete from) "code_chunks"/', $sql) === 1));
        $this->assertCount(7, array_filter($firstQueries, fn (string $sql): bool => str_contains($sql, '"chunk_index" =')));
        $this->assertCount(0, array_filter($repeatQueries, fn (string $sql): bool => str_contains($sql, '"chunk_index" =')));
        $this->assertSame($context, app(BuildContext::class)->build($revision->id, 'What does greet do?', 'keyword', 'qwen2.5-coder:7b'));
        $this->assertSame(['keep' => true], $revision->fresh()->metadata['unrelated']);
        // Explicit CLI/Research rebuilding still performs generation and keeps its original result contract.
        DB::enableQueryLog();
        try {
            $this->assertSame(['files' => 1, 'chunks' => 7, 'created' => 0, 'updated' => 0], $builder->handle($revision->id));
            $queries = array_column(DB::getQueryLog(), 'query');
            $this->assertCount(1, array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "code_symbols"')));
            $this->assertCount(7, array_filter($queries, fn (string $sql): bool => str_contains($sql, '"chunk_index" =')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    #[DataProvider('inconsistentPreparations')]
    public function test_partial_stale_or_inconsistent_preparation_is_repaired(string $damage): void
    {
        [$revision] = $this->indexed(['Example.php' => (string) file_get_contents(base_path('tests/Fixtures/CodeChunking/Example.php'))]);
        $builder = app(BuildRevisionChunks::class);
        $builder->ensurePrepared($revision->id);
        $context = app(BuildContext::class)->build($revision->id, 'What does greet do?', 'keyword', 'qwen2.5-coder:7b');
        $chunk = CodeChunk::query()->orderBy('chunk_index')->firstOrFail();
        $metadata = $revision->refresh()->metadata;
        match ($damage) {
            'partial' => $chunk->delete(),
            'content' => $chunk->update(['content' => 'Corrupted persisted source']),
            'range' => $chunk->update(['end_line' => 999]),
            'extra' => $chunk->replicate()->forceFill(['chunk_index' => 999])->save(),
            'negative index' => $chunk->replicate()->forceFill(['chunk_index' => -1])->save(),
            'version' => $metadata['chunk_preparation']['algorithm_version'] = 'obsolete',
            'identity' => $metadata['chunk_preparation']['identity'] = str_repeat('0', 64),
            'legacy' => $metadata = array_diff_key($metadata, ['chunk_preparation' => true]),
        };
        $revision->update(['metadata' => $metadata]);

        $this->assertFalse($builder->ensurePrepared($revision->id)['reused']);
        $this->assertSame(7, CodeChunk::query()->count());
        $this->assertSame($context, app(BuildContext::class)->build($revision->id, 'What does greet do?', 'keyword', 'qwen2.5-coder:7b'));
        $this->assertTrue($builder->ensurePrepared($revision->id)['reused']);
    }

    /** @return array<string, array{string}> */
    public static function inconsistentPreparations(): array
    {
        return ['partial' => ['partial'], 'content' => ['content'], 'range' => ['range'], 'extra' => ['extra'], 'negative index' => ['negative index'],
            'version' => ['version'], 'identity' => ['identity'], 'legacy' => ['legacy']];
    }

    public function test_new_revisions_and_changed_symbols_require_independent_preparation(): void
    {
        $source = (string) file_get_contents(base_path('tests/Fixtures/CodeChunking/Example.php'));
        [$first, $root] = $this->indexed(['Example.php' => $source]);
        [$second] = $this->indexed(['Example.php' => $source], $first->project);
        $builder = app(BuildRevisionChunks::class);
        $this->assertFalse($builder->ensurePrepared($first->id)['reused']);
        $this->assertFalse($builder->ensurePrepared($second->id)['reused']);
        $this->assertTrue($builder->ensurePrepared($first->id)['reused']);
        $this->assertSame(7, CodeChunk::query()->where('project_revision_id', $second->id)->count());
        DB::table('code_symbols')->where('project_revision_id', $first->id)->update(['visibility' => 'private']);
        app(PhpRevisionAnalyzer::class)->analyze($first, $root);
        $this->assertArrayNotHasKey('chunk_preparation', $first->fresh()->metadata);
        $this->assertFalse($builder->ensurePrepared($first->id)['reused']);
        $this->assertTrue($builder->ensurePrepared($second->id)['reused']);
    }

    public function test_empty_preparations_are_ready_and_revisions_are_independent(): void
    {
        [$first] = $this->indexed(['empty.php' => '']);
        [$second] = $this->indexed(['README.md' => 'No PHP files'], $first->project);
        $builder = app(BuildRevisionChunks::class);
        foreach ([$first, $second] as $revision) {
            $this->assertFalse($builder->ensurePrepared($revision->id)['reused']);
            $repeat = $builder->ensurePrepared($revision->id);
            $this->assertTrue($repeat['reused']);
            $this->assertSame(0, $repeat['chunks']);
            $this->assertFalse($builder->ensurePrepared($revision->id, ChunkingProfile::ProductSource)['reused']);
            $this->assertTrue($builder->ensurePrepared($revision->id, ChunkingProfile::ProductSource)['reused']);
            $this->assertSame([], app(ProductKeywordRetrieval::class)->retrieve($revision->id, 'answer', ChunkingProfile::ProductSource));
        }
        $this->assertNotSame($first->fresh()->metadata['chunk_preparation']['identity'], $second->fresh()->metadata['chunk_preparation']['identity']);
    }

    public function test_eloquent_reanalysis_preserves_prepared_chunks_and_replaces_derived_facts(): void
    {
        $files = [];
        foreach (['BaseRecord.php', 'Models.php', 'Unsupported.php'] as $path) {
            $files[$path] = (string) file_get_contents(base_path('tests/Fixtures/LaravelModels/'.$path));
        }
        [$revision, $root] = $this->indexed($files);
        $builder = app(BuildRevisionChunks::class);
        $builder->ensurePrepared($revision->id);
        $chunks = CodeChunk::query()->orderBy('id')->get()->toArray();
        $preparation = $revision->fresh()->metadata['chunk_preparation'];
        $counts = [DB::table('laravel_models')->count(), DB::table('laravel_model_relations')->count()];
        $context = app(BuildContext::class)->build($revision->id, 'How are Album tracks related?', 'structure_aware', 'qwen2.5-coder:7b');

        app(PhpRevisionAnalyzer::class)->analyze($revision, $root);

        $this->assertSame($counts, [DB::table('laravel_models')->count(), DB::table('laravel_model_relations')->count()]);
        $this->assertSame($chunks, CodeChunk::query()->orderBy('id')->get()->toArray());
        $this->assertSame($preparation, $revision->fresh()->metadata['chunk_preparation']);
        $this->assertTrue($builder->ensurePrepared($revision->id)['reused']);
        $this->assertSame($context, app(BuildContext::class)->build($revision->id, 'How are Album tracks related?', 'structure_aware', 'qwen2.5-coder:7b'));
    }

    public function test_failed_preparation_rolls_back_and_can_recover(): void
    {
        [$revision, $root] = $this->indexed(['a.php' => '<?php echo 1;', 'z.php' => '<?php echo 2;']);
        file_put_contents($root.'/z.php', '<?php echo 99;');
        $builder = app(BuildRevisionChunks::class);
        try {
            $builder->ensurePrepared($revision->id);
            $this->fail('An invalid snapshot must not be prepared.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('differs from its indexed hash', $exception->getMessage());
        }
        $this->assertDatabaseCount('code_chunks', 0);
        $this->assertArrayNotHasKey('chunk_preparation', $revision->fresh()->metadata);
        file_put_contents($root.'/z.php', '<?php echo 2;');
        $this->assertFalse($builder->ensurePrepared($revision->id)['reused']);
        $this->assertTrue($builder->ensurePrepared($revision->id)['reused']);
    }

    #[DataProvider('snapshotDamage')]
    public function test_ready_preparation_still_rejects_damaged_snapshot(string $damage): void
    {
        [$revision, $root] = $this->indexed(['a.php' => '<?php echo 1;']);
        $builder = app(BuildRevisionChunks::class);
        $builder->ensurePrepared($revision->id);
        if ($damage === 'tampered') {
            file_put_contents($root.'/a.php', '<?php echo 99;');
        } elseif ($damage === 'missing') {
            unlink($root.'/a.php');
        } else {
            Storage::disk('repository_snapshots')->put('outside.php', '<?php echo 1;');
            unlink($root.'/a.php');
            $this->createTestSymlink(Storage::disk('repository_snapshots')->path('outside.php'), $root.'/a.php');
        }
        $this->expectException(RuntimeException::class);
        $builder->ensurePrepared($revision->id);
    }

    /** @return array<string, array{string}> */
    public static function snapshotDamage(): array
    {
        return ['tampered' => ['tampered'], 'missing' => ['missing'], 'symlink' => ['symlink']];
    }

    public function test_revisions_are_isolated_and_failed_builds_roll_back(): void
    {
        [$first, $root] = $this->indexed(['a.php' => '<?php echo 1;', 'z.php' => '<?php echo 2;']);
        [$second] = $this->indexed(['a.php' => '<?php echo 3;'], $first->project);
        $builder = app(BuildRevisionChunks::class);
        $builder->handle($first->id);
        $builder->handle($second->id);
        $before = CodeChunk::query()->orderBy('id')->get()->toArray();
        $builder->handle($first->id);
        $this->assertSame($before, CodeChunk::query()->orderBy('id')->get()->toArray());
        CodeChunk::query()->where('project_revision_id', $first->id)->orderBy('id')->first()->update(['content' => 'Must survive rollback']);
        $before = CodeChunk::query()->orderBy('id')->get()->toArray();
        file_put_contents($root.'/z.php', '<?php echo 99;');
        $this->artisan('thesis:build-chunks', ['revisionId' => $first->id])->expectsOutputToContain('differs from its indexed hash')->assertFailed();
        $this->assertSame($before, CodeChunk::query()->orderBy('id')->get()->toArray());
    }

    public function test_missing_invalid_and_unindexed_revisions_fail_clearly(): void
    {
        $this->artisan('thesis:build-chunks', ['revisionId' => 'invalid'])->expectsOutputToContain('positive integer')->assertFailed();
        $this->artisan('thesis:build-chunks', ['revisionId' => '0'])->assertFailed();
        $this->artisan('thesis:build-chunks', ['revisionId' => 2147483647])->expectsOutputToContain('does not exist')->assertFailed();
        [$revision] = $this->indexed(['a.php' => '<?php echo 1;']);
        $revision->indexRuns()->update(['status' => 'running']);
        $this->artisan('thesis:build-chunks', ['revisionId' => $revision->id])->expectsOutputToContain('completed PHP index')->assertFailed();
        $this->assertDatabaseCount('code_chunks', 0);
    }

    public function test_missing_snapshot_and_path_traversal_are_rejected(): void
    {
        [$revision] = $this->indexed(['a.php' => '<?php echo 1;']);
        $file = $revision->codeFiles()->sole();
        $file->update(['path' => '../outside.php']);
        $this->artisan('thesis:build-chunks', ['revisionId' => $revision->id])->expectsOutputToContain('Invalid snapshot-relative path')->assertFailed();
        $file->update(['path' => 'missing.php']);
        $this->artisan('thesis:build-chunks', ['revisionId' => $revision->id])->expectsOutputToContain('missing or outside')->assertFailed();
        $revision->update(['metadata' => []]);
        $this->artisan('thesis:build-chunks', ['revisionId' => $revision->id])->expectsOutputToContain('no usable private snapshot')->assertFailed();
        $this->assertDatabaseCount('code_chunks', 0);
    }

    public function test_symbolic_links_cannot_substitute_snapshot_files(): void
    {
        [$revision, $root] = $this->indexed(['a.php' => '<?php echo 1;']);
        $disk = Storage::disk('repository_snapshots');
        $disk->put('outside.php', '<?php echo 1;');
        unlink($root.'/a.php');
        $this->createTestSymlink($disk->path('outside.php'), $root.'/a.php');
        $this->artisan('thesis:build-chunks', ['revisionId' => $revision->id])
            ->expectsOutputToContain('must not contain symbolic links')->assertFailed();
        $this->assertDatabaseCount('code_chunks', 0);
    }

    public function test_product_profile_prepares_supported_sources_and_repairs_its_own_rows(): void
    {
        $files = [
            'app/Runner.php' => '<?php function run(): int { return 1; }',
            'resources/js/session.js' => 'export const session = true;',
            'resources/js/login.jsx' => 'export const login = <button />;',
            'resources/js/auth.ts' => "export const start = true;\r\nexport const retrySession = true;\n",
            'resources/js/Order.tsx' => 'export const order = <main />;',
            'resources/views/orders.blade.php' => '<main>{{ $order->id }}</main>',
            'database/schemas/orders.sql' => 'CREATE TABLE orders (id bigint);',
            '.env.ts' => 'excluded',
            'node_modules/session.ts' => 'excluded',
            'storage/query.sql' => 'excluded',
            'secrets/private.pem' => 'excluded',
            'settings.json' => '{"session": true}',
            'binary.js' => "\x00binary",
            'large.ts' => str_repeat('x', ProductSourceChunker::MAX_FILE_BYTES + 1),
        ];
        [$revision, $root] = $this->indexed($files);
        [$other] = $this->indexed(['resources/js/auth.ts' => 'export const unreachable = true;'], $revision->project);
        $builder = app(BuildRevisionChunks::class);
        $legacy = fn () => CodeChunk::query()->where('chunking_profile', ChunkingProfile::PhpLines->value)->orderBy('id')->get()->toArray();
        $v2 = fn () => CodeChunk::query()->where('project_revision_id', $revision->id)->where('chunking_profile', ChunkingProfile::ProductSource->value);
        $builder->handle($revision->id);
        $original = $legacy();
        $this->assertFalse($builder->ensurePrepared($revision->id, ChunkingProfile::ProductSource)['reused']);
        $this->assertTrue($builder->ensurePrepared($revision->id, ChunkingProfile::ProductSource)['reused']);
        $chunks = $v2()->get()->keyBy('metadata.path');
        $this->assertEqualsCanonicalizing(array_slice(array_keys($files), 0, 7), $chunks->keys()->all());
        $typescript = $chunks['resources/js/auth.ts'];
        $this->assertSame($files['resources/js/auth.ts'], $typescript->content);
        $this->assertSame([1, 2], [$typescript->start_line, $typescript->end_line]);
        $this->assertSame('TypeScript', $typescript->metadata['language']);
        $this->assertSame(hash('sha256', $typescript->content), $typescript->metadata['content_hash']);
        $builder->handle($revision->id);
        $this->assertSame($chunks->pluck('id')->sort()->values()->all(), $v2()->orderBy('id')->pluck('id')->all());
        $this->assertSame($original, $legacy());
        $v2()->whereKey($typescript->id)->delete();
        $this->assertFalse($builder->ensurePrepared($revision->id, ChunkingProfile::ProductSource)['reused']);
        $restored = $v2()->get()->sole(fn (CodeChunk $chunk): bool => $chunk->metadata['path'] === 'resources/js/auth.ts');
        $this->assertSame($typescript->metadata, $restored->metadata);
        $this->assertSame($original, $legacy());

        $builder->ensurePrepared($other->id, ChunkingProfile::ProductSource);
        $context = app(BuildContext::class)->buildForProfile($revision->id, 'resources/js/auth.ts retrySession', 'keyword', 'qwen2.5-coder:7b',
            ContextProfile::fromThesis(), keywordOverride: app(ProductKeywordRetrieval::class), chunkingProfile: ChunkingProfile::ProductSource);
        $this->assertSame($restored->metadata['stable_id'], $context['selected_chunks'][0]['chunk_id']);
        $this->assertStringContainsString('export const retrySession', $context['prompt']);
        $this->assertStringNotContainsString('unreachable', $context['prompt']);

        file_put_contents($root.'/resources/js/auth.ts', 'tampered');
        $this->expectExceptionMessage('differs from its indexed hash');
        $builder->ensurePrepared($revision->id, ChunkingProfile::ProductSource);
    }

    public function test_product_profile_keeps_bounded_php_continuations_and_accurate_line_ranges(): void
    {
        $php = "<?php\nclass Large\n{\n    public function run(): void\n    {\n"
            .str_repeat('        // '.str_repeat('x', 90)."\n", 70)."        \$lateEvidence = 42;\n    }\n}\n";
        $js = "const first = true;\n".str_repeat('x', ProductSourceChunker::MAX_CHUNK_BYTES + 1)."\nconst last = true;\n";
        [$revision] = $this->indexed(['Large.php' => $php, 'example.js' => $js]);
        $builder = app(BuildRevisionChunks::class);
        $builder->handle($revision->id);
        $builder->ensurePrepared($revision->id, ChunkingProfile::ProductSource);
        $chunks = CodeChunk::query()->where('chunking_profile', ChunkingProfile::ProductSource->value)->orderBy('chunk_index')->get();
        $phpChunks = $chunks->filter(fn (CodeChunk $chunk): bool => $chunk->metadata['path'] === 'Large.php');
        $this->assertSame($php, $phpChunks->pluck('content')->implode(''));
        $this->assertGreaterThan(3, $phpChunks->count());
        foreach ($phpChunks as $chunk) {
            $this->assertLessThanOrEqual(ProductSourceChunker::MAX_CHUNK_BYTES, strlen($chunk->content));
            $this->assertLessThanOrEqual(40, $chunk->end_line - $chunk->start_line + 1);
        }
        $late = $phpChunks->sole(fn (CodeChunk $chunk): bool => str_contains($chunk->content, 'lateEvidence'));
        $this->assertSame('Large::run', $late->metadata['symbol_name']);
        $this->assertSame([1, 3], $chunks->filter(fn (CodeChunk $chunk): bool => $chunk->metadata['path'] === 'example.js')->pluck('start_line')->values()->all());
    }

    /** @param array<string, string> $files
     * @return array{ProjectRevision, string}
     */
    private function indexed(array $files, ?Project $project = null): array
    {
        $project ??= User::factory()->create()->projects()->create(['name' => 'Chunk fixture', 'slug' => 'chunk-fixture']);
        $source = $project->sources()->firstOrCreate(['name' => 'Fixture'], ['type' => 'local']);
        $revision = new ProjectRevision(['identifier' => 'fixture-'.$source->revisions()->count()]);
        $revision->project()->associate($project);
        $source->revisions()->save($revision);
        $path = 'projects/'.$project->id.'/revisions/'.$revision->id;
        $disk = Storage::disk('repository_snapshots');
        foreach ($files as $name => $content) {
            $disk->put($path.'/'.$name, $content);
        }
        $revision->update(['metadata' => ['snapshot' => ['disk' => 'repository_snapshots', 'path' => $path]]]);
        $root = $disk->path($path);
        app(RepositoryInventoryScanner::class)->scan(new ResolvedRepositorySnapshot($revision, $root, 'fixture', false, []));
        $analysis = app(PhpRevisionAnalyzer::class)->analyze($revision, $root);
        $run = new IndexRun(['status' => 'completed', 'trigger' => 'manual', 'statistics' => ['php_files_analyzed' => $analysis->filesAnalyzed]]);
        $run->project()->associate($project);
        $revision->indexRuns()->save($run);

        return [$revision, $root];
    }
}
