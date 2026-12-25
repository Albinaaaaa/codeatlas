<?php

namespace App\CodeRetrieval;

use App\CodeChunking\BuildRevisionChunks;
use App\CodeChunking\ChunkingProfile;
use App\ContextBuilding\BuildContext;
use App\ContextBuilding\ContextProfile;
use App\Models\IndexRun;
use App\Models\User;
use App\PhpAnalysis\PhpRevisionAnalyzer;
use App\RepositoryScanning\RepositoryInventoryScanner;
use App\RepositoryScanning\RepositorySnapshotMaterializer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** @phpstan-import-type Candidate from RetrievalStrategy */
final readonly class ProductRetrievalBenchmark
{
    public function __construct(
        private RepositorySnapshotMaterializer $snapshots,
        private RepositoryInventoryScanner $inventory,
        private PhpRevisionAnalyzer $analyzer,
        private BuildRevisionChunks $chunks,
        private BuildContext $context,
        private BaselineRetrieval $baseline,
        private KeywordRetrieval $keyword,
        private StructureAwareRetrieval $structure,
        private ProductKeywordRetrieval $keywordV2,
        private SmartRetrieval $smart,
    ) {}

    /** @return array<string,mixed> */
    public function run(string $subset, string $applicationRevision, bool $includeTrace, bool $compareChunking = false, bool $workflow = false): array
    {
        $fixtures = base_path('tests/Fixtures/ProductRetrieval');
        $temporary = sys_get_temp_dir().'/codeatlas-retrieval-'.Str::uuid();
        $rootKey = 'filesystems.disks.repository_snapshots.root';
        $originalRoot = config($rootKey);
        $disk = Storage::disk('repository_snapshots');
        config([$rootKey => $temporary.'/snapshots']);
        Storage::set('repository_snapshots', Storage::build(['driver' => 'local', 'root' => $temporary.'/snapshots']));
        DB::beginTransaction();
        try {
            return $this->evaluate($fixtures, $temporary, $subset, $applicationRevision, $includeTrace, $compareChunking, $workflow);
        } finally {
            DB::rollBack();
            Storage::set('repository_snapshots', $disk);
            config([$rootKey => $originalRoot]);
            File::deleteDirectory($temporary);
        }
    }

    /** @return array<string,mixed> */
    private function evaluate(string $fixtures, string $temporary, string $subset, string $applicationRevision, bool $includeTrace, bool $compareChunking, bool $workflow): array
    {
        $roots = $workflow ? [] : ['orders' => base_path('tests/Fixtures/Repositories/laravel-orders')];
        $sources = $workflow ? require $fixtures.'/workflow-repositories.php' : ['synthetic' => require $fixtures.'/synthetic.php'];
        foreach ($sources as $repository => $files) {
            $roots[$repository] = $temporary.'/'.$repository;
            foreach ($files as $path => $source) {
                $file = $roots[$repository].'/'.$path;
                File::ensureDirectoryExists(dirname($file));
                File::put($file, $source);
            }
        }
        $audit = json_decode(File::get($fixtures.'/audit-baseline.json'), true, flags: JSON_THROW_ON_ERROR);
        $configuration = require $fixtures.'/profiles.php';
        $result = [
            'application_revision' => $applicationRevision !== '' ? $applicationRevision : null,
            'audit_revision' => $audit['application_revision'],
            'fixture_versions' => $this->fileHashes($fixtures, ['diagnostic.php', 'evaluation.php', 'synthetic.php', 'profiles.php']),
            'algorithm_sha256' => $this->fileHashes(app_path('CodeRetrieval'), [
                'BaselineRetrieval.php', 'KeywordRetrieval.php', 'StructureAwareRetrieval.php', 'ProductKeywordRetrieval.php', 'ProductKeywordQuery.php',
            ]),
            'strategy_versions' => ['baseline' => 1, 'keyword' => 1, 'structure_aware' => 1, 'keyword_v2' => 2],
            'chunk_version' => ChunkingProfile::PhpLines->value,
            'audit_mismatches' => [],
        ];
        if ($workflow) {
            $result['dataset'] = 'workflow-v1';
            $result['strategy_versions'] = ['keyword_v2' => 2, 'smart' => SmartRetrieval::VERSION];
            $result['fixture_versions'] = $this->fileHashes($fixtures, ['workflow-v1.php', 'workflow-repositories.php', 'profiles.php']);
            $result['algorithm_sha256'] += $this->fileHashes(app_path('CodeRetrieval'), ['SmartRetrieval.php', 'UnderstandProductQuery.php', 'SmartEvidence.php']);
        }
        $revisions = [];
        foreach ($roots as $name => $root) {
            $project = User::factory()->create()->projects()->create(['name' => 'Retrieval benchmark', 'slug' => 'retrieval-'.$name.'-'.Str::random(10)]);
            $source = $project->sources()->create(['name' => 'Benchmark fixture', 'type' => 'local']);
            $snapshot = $this->snapshots->materialize($project, $source, $root);
            $revision = $snapshot->revision;
            $this->inventory->scan($snapshot);
            $analysis = $this->analyzer->analyze($revision, $snapshot->rootPath);
            $run = new IndexRun(['status' => 'completed', 'trigger' => 'manual', 'statistics' => ['php_files_analyzed' => $analysis->filesAnalyzed]]);
            $run->project()->associate($project);
            $revision->indexRuns()->save($run);
            $this->chunks->ensurePrepared($revision->id);
            if ($compareChunking) {
                $this->chunks->ensurePrepared($revision->id, ChunkingProfile::ProductSource);
            }
            $revisions[$name] = $revision->id;
            $result['fixtures'][$name] = $snapshot->fingerprint;
            if (! $workflow && $snapshot->fingerprint !== $audit['fixtures'][$name]) {
                $result['audit_mismatches'][] = "$name/snapshot";
            }
        }

        if ($workflow) {
            return $this->evaluateWorkflows($fixtures, $roots, $revisions, $configuration, $result, $includeTrace);
        }

        $strategies = ['baseline' => $this->baseline, 'keyword' => $this->keyword, 'structure_aware' => $this->structure, 'keyword_v2' => $this->keywordV2];
        $productMethod = 'keyword_v2_product_chunks';
        if ($compareChunking) {
            $strategies[$productMethod] = $this->keywordV2;
            $result['strategy_versions'][$productMethod] = 2;
            $result['chunking_profiles'][$productMethod] = ChunkingProfile::ProductSource->value;
            $result['chunking_algorithm_sha256'] = $this->fileHashes(app_path('CodeChunking'), ['PhpCodeChunker.php', 'ProductSourceChunker.php']);
        }
        $groups = [];
        foreach ($subset === 'all' ? ['diagnostic', 'evaluation'] : [$subset] as $set) {
            foreach (require $fixtures.'/'.$set.'.php' as $id => $item) {
                [$corpus, $question, $required] = $item;
                $language = $item[3] ?? (in_array($id, ['O4', 'S11'], true) ? 'uk' : 'en');
                $exact = $item[4] ?? in_array($id, ['O1', 'O5', 'S3', 'S4', 'S8', 'S9', 'S10'], true);
                foreach ($required as [$path, $start, $end]) {
                    $file = file($roots[$corpus].'/'.$path);
                    if ($file === false || $start < 1 || $start > $end || $end > count($file)) {
                        throw new RuntimeException('Benchmark evidence points to an invalid line range.');
                    }
                }
                $tags = array_filter(['all', $language, $exact ? 'exact' : null,
                    count(array_unique(array_column($required, 0))) > 1 ? 'cross_file' : null, $required === [] ? 'no_evidence' : null]);
                foreach ($strategies as $method => $strategy) {
                    $chunking = $method === $productMethod ? ChunkingProfile::ProductSource : ChunkingProfile::PhpLines;
                    $retrieve = fn () => $strategy->retrieve($revisions[$corpus], $question, $chunking);
                    [$candidates, $retrievalMs] = $this->sample($retrieve);
                    $original = $audit['cases'][$id][$method] ?? null;
                    if ($original !== null && $original['order'] !== self::signature($candidates, ['chunk_id', 'rank', 'score', 'reason'])) {
                        $result['audit_mismatches'][] = "$id/$method/order";
                    }
                    foreach ($configuration['profiles'] as $profileName => [$model, $window, $output, $allowance, $protocol]) {
                        $profile = new ContextProfile(4096, $window, $output, 20, $allowance, $configuration['template'], '1.1.0', $protocol);
                        $override = $strategy === $this->keywordV2 ? $this->keywordV2 : null;
                        $build = fn () => $this->context->buildForProfile($revisions[$corpus], $question,
                            $override === null ? $method : 'keyword', $model, $profile, keywordOverride: $override, chunkingProfile: $chunking);
                        [$context, $contextMs] = $this->sample($build);
                        $result['profiles'][$profileName] = $context['limits'] + [
                            'estimator' => $profile->estimator, 'prompt_version' => $profile->promptVersion, 'protocol_version' => $profile->protocolVersion,
                        ];
                        if ($original !== null) {
                            $signature = [
                                'prompt' => $context['prompt_hash'],
                                'excluded' => self::signature($context['rejected_chunks'], ['chunk_id', 'rejection_reason']),
                            ];
                            if ($signature !== $original['profiles'][$profileName] || $context['limits'] !== $audit['profiles'][$profileName]) {
                                $result['audit_mismatches'][] = "$id/$method/$profileName";
                            }
                        }
                        $metrics = $this->measure($required, $candidates, $context, $retrievalMs, $contextMs);
                        foreach ($tags as $tag) {
                            $groups[$set][$tag][$method][$profileName][] = $metrics;
                        }
                        if ($includeTrace) {
                            $result['cases'][$id]['question'] = $question;
                            $result['cases'][$id]['required'] = $required;
                            $result['cases'][$id]['methods'][$method]['candidates'] = $candidates;
                            $result['cases'][$id]['methods'][$method][$profileName] = [
                                'metrics' => $metrics, 'selected' => $context['selected_chunks'], 'excluded' => $context['rejected_chunks'],
                                'token_usage' => $context['token_usage'], 'prompt_sha256' => $context['prompt_hash'],
                            ];
                        }
                    }
                }
            }
        }
        foreach ($groups as $set => $tags) {
            foreach ($tags as $tag => $methods) {
                foreach ($methods as $method => $profiles) {
                    foreach ($profiles as $profile => $samples) {
                        $result['summary'][$set][$tag][$method][$profile] = $this->aggregate($samples);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  array<string,string>  $roots
     * @param  array<string,int>  $revisions
     * @param  array<string,mixed>  $configuration
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    private function evaluateWorkflows(string $fixtures, array $roots, array $revisions, array $configuration, array $result, bool $trace): array
    {
        $samples = [];
        foreach (require $fixtures.'/workflow-v1.php' as $set => $cases) {
            foreach ($cases as $id => [$repository, $question, $required, $group, $expected]) {
                foreach ($required as [$path, $first, $last]) {
                    $lines = file($roots[$repository].'/'.$path);
                    if ($lines === false || $first < 1 || $last < $first || $last > count($lines)) {
                        throw new RuntimeException('Workflow fixture has an invalid evidence range: '.$id);
                    }
                }
                $revision = $revisions[$repository];
                $chunking = ChunkingProfile::PhpLines;
                $tags = ['all', $group, preg_match('/\p{Cyrillic}/u', $question) === 1 ? 'uk' : 'en'];
                if (count(array_unique(array_column($required, 0))) > 1) {
                    $tags[] = 'cross_file';
                }
                foreach (['keyword_v2', 'smart'] as $method) {
                    $search = $method === 'smart'
                        ? fn () => $this->smart->search($revision, $question, $chunking)
                        : fn () => $this->keywordV2->retrieve($revision, $question, $chunking);
                    [$retrieved, $time] = $this->sample($search);
                    $candidates = $retrieved instanceof SmartEvidence ? $retrieved->candidates : $retrieved;
                    foreach ($configuration['profiles'] as $name => [$model, $window, $output, $allowance, $protocol]) {
                        $contextProfile = new ContextProfile(4096, $window, $output, 20, $allowance, $configuration['template'], '1.1.0', $protocol);
                        $build = function () use ($search, $method, $revision, $question, $model, $contextProfile, $chunking): array {
                            $evidence = $method === 'smart' ? $search() : null;

                            return $this->context->buildForProfile($revision, $question, $method === 'smart' ? 'smart' : 'keyword', $model,
                                $contextProfile, keywordOverride: $this->keywordV2, chunkingProfile: $chunking, preparedCandidates: $evidence?->candidates);
                        };
                        [$context, $elapsed] = $this->sample($build);
                        DB::enableQueryLog();
                        DB::flushQueryLog();
                        try {
                            $build();
                            $queries = count(DB::getQueryLog());
                        } finally {
                            DB::disableQueryLog();
                            DB::flushQueryLog();
                        }
                        $assessment = $retrieved instanceof SmartEvidence ? $retrieved->assess($context['selected_chunks']) : null;
                        $sent = $assessment === null || $assessment['status'] === 'sufficient';
                        $metrics = $this->measure($required, $candidates, $context, $time, $elapsed);
                        $metrics += [
                            'outbound_coverage' => $required === [] ? null : ($sent ? $metrics['context_coverage'] : 0),
                            'outbound_complete' => (int) ($sent && $metrics['all_required'] === 1),
                            'false_positive' => $expected === 'no_evidence' ? (int) ($sent && $context['selected_chunks'] !== []) : null,
                            'correct_clarification' => $expected === 'ambiguous' ? (int) ($assessment !== null && $assessment['status'] === 'ambiguous') : null,
                            'irrelevant_sorting' => array_any($required, fn ($row) => $row[0] === 'app/Http/Controllers/RecordController.php') ? null
                                : (int) array_any($context['selected_chunks'], fn ($chunk) => in_array($chunk['path'], [
                                    'app/Http/Controllers/RecordController.php', 'database/migrations/2026_01_02_000000_create_media_table.php',
                                ], true)),
                            'database_queries' => $queries,
                        ];
                        foreach ($tags as $tag) {
                            $samples[$set][$tag][$method][$name][] = $metrics;
                        }
                        if ($trace) {
                            $result['cases'][$id]['question'] = $question;
                            $result['cases'][$id]['required'] = $required;
                            $result['cases'][$id]['methods'][$method][$name] = ['candidates' => $candidates, 'selected' => $context['selected_chunks'],
                                'excluded' => $context['rejected_chunks'], 'assessment' => $assessment, 'metrics' => $metrics,
                                'ranking_rejections' => $retrieved instanceof SmartEvidence ? $retrieved->rejected : [],
                                'query' => $retrieved instanceof SmartEvidence ? ['terms' => $retrieved->query->terms, 'scope' => $retrieved->query->scope,
                                    'identifiers' => $retrieved->query->identifiers, 'categories' => $retrieved->categories] : null];
                        }
                    }
                }
            }
        }
        foreach ($samples as $set => $tags) {
            foreach ($tags as $tag => $methods) {
                foreach ($methods as $method => $profiles) {
                    foreach ($profiles as $name => $metrics) {
                        $result['summary'][$set][$tag][$method][$name] = $this->aggregate($metrics);
                    }
                }
            }
        }

        return $result;
    }

    /** @param list<string> $files
     * @return array<string,string|false>
     */
    private function fileHashes(string $directory, array $files): array
    {
        return array_combine($files, array_map(fn ($file) => hash_file('sha256', $directory.'/'.$file), $files));
    }

    /** @template T
     * @param  callable(): T  $operation
     * @return array{T, float}
     */
    private function sample(callable $operation): array
    {
        $operation(); // Warm up before taking three samples.
        $times = [];
        for ($run = 0; $run < 3; $run++) {
            $started = hrtime(true);
            $result = $operation();
            $times[] = (hrtime(true) - $started) / 1e6;
        }
        sort($times);

        return [$result, $times[1]];
    }

    /**
     * @param  list<array{string,int,int,string}>  $required
     * @param  list<Candidate>  $candidates
     * @param  array<string,mixed>  $context
     * @return array<string,int|float|null>
     */
    private function measure(array $required, array $candidates, array $context, float $retrievalMs, float $contextMs): array
    {
        $hits = array_filter($candidates, fn (array $chunk) => array_any($required, fn ($range) => $chunk['path'] === $range[0] && $chunk['start_line'] <= $range[2] && $chunk['end_line'] >= $range[1]));
        $top = array_slice($candidates, 0, 5);
        $selected = $context['selected_chunks'];
        $covered = $this->coverage($required, $selected);

        return [
            'precision_at_5' => $top === [] ? 0 : count(array_filter(array_keys($hits), fn (int $offset) => $offset < 5)) / count($top),
            'recall_at_5' => $this->coverage($required, $top),
            'mrr' => $required === [] ? null : ($hits === [] ? 0 : 1 / ((int) array_key_first($hits) + 1)),
            'candidate_coverage' => $this->coverage($required, $candidates),
            'context_coverage' => $covered,
            'all_required' => (int) ($covered === 1.0),
            'no_match' => (int) ($required === [] && $candidates === []),
            'irrelevant_candidates' => count($candidates) - count($hits),
            'source_utilization' => $context['token_usage']['source_tokens'] / $context['limits']['source_context_tokens'],
            'window_utilization' => $context['token_usage']['total_reserved_tokens'] / $context['limits']['context_window_tokens'],
            'retrieval_ms' => $retrievalMs,
            'context_ms' => $contextMs,
        ];
    }

    /**
     * @param  list<array{string,int,int,string}>  $required
     * @param  list<Candidate>  $chunks
     */
    private function coverage(array $required, array $chunks): ?float
    {
        if ($required === []) {
            return null;
        }
        $full = 0;
        foreach ($required as [$path, $start, $end]) {
            foreach (range($start, $end) as $line) {
                if (! array_any($chunks, fn ($chunk) => $chunk['path'] === $path && $chunk['start_line'] <= $line && $chunk['end_line'] >= $line)) {
                    continue 2;
                }
            }
            $full++;
        }

        return $full / count($required);
    }

    /**
     * @param  list<array<string,int|float|null>>  $samples
     * @return array<string,int|float|null>
     */
    private function aggregate(array $samples): array
    {
        $summary = ['questions' => count($samples)];
        foreach (array_keys($samples[0]) as $metric) {
            $values = array_values(array_filter(array_column($samples, $metric), fn ($value) => $value !== null));
            if (str_ends_with($metric, '_ms')) {
                sort($values);
                $middle = intdiv(count($values), 2);
                $summary[$metric.'_median'] = count($values) % 2 === 0 ? ($values[$middle - 1] + $values[$middle]) / 2 : $values[$middle];
                $summary[$metric.'_p95'] = $values[(int) ceil(0.95 * count($values)) - 1];
            } else {
                $sum = array_sum($values);
                $summary[$metric] = in_array($metric, ['all_required', 'no_match', 'outbound_complete'], true) ? $sum
                    : ($values === [] ? null : $sum / count($values));
            }
        }

        return $summary;
    }

    /** @param list<array<string,mixed>> $rows
     * @param  list<string>  $keys
     */
    private static function signature(array $rows, array $keys): string
    {
        return hash('sha256', implode("\n", array_map(fn ($row) => implode('|', array_map(fn ($key) => (string) ($row[$key] ?? ''), $keys)), $rows)));
    }
}
