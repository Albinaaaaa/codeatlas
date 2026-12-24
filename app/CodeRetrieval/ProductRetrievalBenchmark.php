<?php

namespace App\CodeRetrieval;

use App\CodeChunking\BuildRevisionChunks;
use App\CodeChunking\PhpCodeChunker;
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
    ) {}

    /** @return array<string,mixed> */
    public function run(string $subset, string $applicationRevision, bool $includeTrace): array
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
            return $this->evaluate($fixtures, $temporary, $subset, $applicationRevision, $includeTrace);
        } finally {
            DB::rollBack();
            Storage::set('repository_snapshots', $disk);
            config([$rootKey => $originalRoot]);
            File::deleteDirectory($temporary);
        }
    }

    /** @return array<string,mixed> */
    private function evaluate(string $fixtures, string $temporary, string $subset, string $applicationRevision, bool $includeTrace): array
    {
        $roots = ['orders' => base_path('tests/Fixtures/Repositories/laravel-orders'), 'synthetic' => $temporary.'/synthetic'];
        foreach (require $fixtures.'/synthetic.php' as $path => $source) {
            $file = $roots['synthetic'].'/'.$path;
            File::ensureDirectoryExists(dirname($file));
            File::put($file, $source);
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
            'chunk_version' => PhpCodeChunker::VERSION,
            'audit_mismatches' => [],
        ];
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
            $revisions[$name] = $revision->id;
            $result['fixtures'][$name] = $snapshot->fingerprint;
            if ($snapshot->fingerprint !== $audit['fixtures'][$name]) {
                $result['audit_mismatches'][] = "$name/snapshot";
            }
        }

        $strategies = ['baseline' => $this->baseline, 'keyword' => $this->keyword, 'structure_aware' => $this->structure, 'keyword_v2' => $this->keywordV2];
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
                    $retrieve = fn () => $strategy->retrieve($revisions[$corpus], $question);
                    [$candidates, $retrievalMs] = $this->sample($retrieve);
                    $original = $audit['cases'][$id][$method] ?? null;
                    if ($original !== null && $original['order'] !== self::signature($candidates, ['chunk_id', 'rank', 'score', 'reason'])) {
                        $result['audit_mismatches'][] = "$id/$method/order";
                    }
                    foreach ($configuration['profiles'] as $profileName => [$model, $window, $output, $allowance, $protocol]) {
                        $profile = new ContextProfile(4096, $window, $output, 20, $allowance, $configuration['template'], '1.1.0', $protocol);
                        $override = $method === 'keyword_v2' ? $this->keywordV2 : null;
                        $build = fn () => $this->context->buildForProfile($revisions[$corpus], $question,
                            $override === null ? $method : 'keyword', $model, $profile, keywordOverride: $override);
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
                $summary[$metric] = in_array($metric, ['all_required', 'no_match'], true) ? $sum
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
