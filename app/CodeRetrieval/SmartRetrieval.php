<?php

namespace App\CodeRetrieval;

use App\CodeChunking\ChunkingProfile;
use App\Models\CodeChunk;
use Illuminate\Support\Facades\DB;

/** @phpstan-import-type Candidate from RetrievalStrategy */
final readonly class SmartRetrieval
{
    public const VERSION = 1;

    private const LIMIT = 24;

    public function __construct(
        private UnderstandProductQuery $understand,
        private RevisionChunks $chunks,
        private ProductKeywordRetrieval $keyword,
    ) {}

    public function search(int $revision, string $question, ChunkingProfile $profile): SmartEvidence
    {
        $query = $this->understand->analyze($question);
        $chunks = $this->chunks->load($revision, $question, $profile);
        $lexical = $this->keyword->rank($chunks, $question);
        if ($chunks === [] || $query->intent === 'unknown') {
            return new SmartEvidence($query, [], [], [], $query->expected);
        }
        if ($query->scope === 'sorting') {
            $ranked = [];
            foreach ($chunks as $chunk) {
                if ($chunk->codeFile->language === 'PHP' && $this->sorting($chunk->content)) {
                    $this->add($ranked, $chunk, 105, ['implementation'], 'verified ordering call');
                }
            }

            return $this->finish($query, $ranked, [], $query->expected, []);
        }
        if (in_array($query->intent, ['exact', 'configuration', 'implementation'], true)) {
            return $this->lexical($query, $chunks, $lexical);
        }

        $scope = ['project_id' => $chunks[0]->project_id, 'project_revision_id' => $revision];
        $byFile = $bySymbol = $byId = [];
        foreach ($chunks as $chunk) {
            $byFile[$chunk->code_file_id][] = $chunk;
            $byId[$this->chunks->id($chunk)] = $chunk;
            if ($chunk->code_symbol_id !== null) {
                $bySymbol[$chunk->code_symbol_id][] = $chunk;
            }
        }

        $models = $this->models($scope);
        $modelsByName = [];
        foreach ($models as $id => $model) {
            $modelsByName[$model['label']][] = $id;
        }
        $entities = $query->intent === 'authentication' ? [] : $this->matchEntities($models, $query);
        $routes = DB::table('laravel_routes')->where($scope)->orderBy('id')->get();
        if ($query->intent === 'architecture') {
            $ranked = [];
            foreach ($routes->take(8) as $route) {
                $this->addRange($ranked, $byFile[(int) $route->code_file_id] ?? [], (int) $route->start_line,
                    (int) $route->end_line, 90, ['implementation', 'entry_point'], 'indexed application entry point');
            }
            foreach (array_slice($models, 0, 8) as $model) {
                foreach ($bySymbol[$model['symbol']] ?? [] as $chunk) {
                    $this->add($ranked, $chunk, 85, ['implementation'], 'indexed application model');
                }
            }

            return $this->finish($query, $ranked, [], $query->expected, []);
        }
        if ($query->intent === 'dependency') {
            $ranked = [];
            $targetSymbols = [];
            foreach ($lexical as $candidate) {
                $symbol = $byId[$candidate['chunk_id']]->codeSymbol;
                if ($symbol && array_intersect(UnderstandProductQuery::words($symbol->qualified_name), $query->topics) !== []) {
                    $targetSymbols[(int) ($symbol->parent_symbol_id ?? $symbol->id)] = true;
                }
            }
            foreach (DB::table('code_relations')->where($scope)->whereIn('type', ['extends', 'implements', 'trait_use'])->orderBy('id')->get() as $edge) {
                if (isset($targetSymbols[(int) $edge->from_symbol_id])) {
                    $this->addRange($ranked, $byFile[(int) $edge->code_file_id] ?? [], (int) $edge->start_line,
                        (int) $edge->end_line, 95, ['implementation'], 'indexed dependency: '.$edge->type);
                    foreach ($bySymbol[(int) $edge->to_symbol_id] ?? [] as $chunk) {
                        $this->add($ranked, $chunk, 80, ['implementation'], 'indexed dependency target');
                    }
                }
            }

            return $this->finish($query, $ranked, [], $query->expected, []);
        }
        $matchedRoutes = [];
        $alternatives = [];
        $inferred = [];
        $genericSubmission = $query->intent === 'data_flow' && $query->topics === [] && in_array('submission', $query->terms, true);
        foreach ($routes as $route) {
            $meta = json_decode($route->metadata ?? '{}', true);
            $method = $meta['controller_method_symbol_id'] ?? null;
            $handler = is_int($method) ? ($bySymbol[$method] ?? []) : [];
            if ($handler === [] || (int) $handler[0]->codeSymbol?->parent_symbol_id !== (int) $route->controller_symbol_id) {
                continue;
            }
            $body = $this->phpCode(implode("\n", array_map(fn (CodeChunk $chunk): string => $chunk->content, $handler)));
            $mutates = in_array($route->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
            $middleware = json_decode($route->middleware ?? '[]', true);
            $permission = is_array($middleware) && array_any($middleware, fn ($name): bool => is_string($name)
                && preg_match('/^(?:can|role|permission):/', $name) === 1);
            $routeWords = UnderstandProductQuery::words($route->uri);
            $account = array_any(['registration', 'login', 'password_recovery'], fn (string $purpose): bool => $this->authRoute($purpose, $routeWords));
            $related = [];
            preg_match_all('~\b([A-Z][A-Za-z0-9_]*)\s*(?:::|\$)|\bnew\s+([A-Z][A-Za-z0-9_]*)\b~', $body, $references, PREG_SET_ORDER);
            foreach ($references as $reference) {
                $name = $reference[2] ?? $reference[1];
                $matches = $modelsByName[$name] ?? [];
                if (count($matches) === 1) {
                    $related[] = $matches[0];
                }
            }
            $controller = (string) $handler[0]->codeSymbol?->qualified_name;
            if (preg_match('~(?:^|\\\\)(\w+)Controller::~', $controller, $matches) === 1) {
                foreach ($modelsByName[$matches[1]] ?? [] as $id) {
                    if (array_intersect($models[$id]['words'], $routeWords) !== []) {
                        $related[] = $id;
                    }
                }
            }
            $related = array_values(array_unique($related));
            if ($mutates && ! $account && $this->persists($body)) {
                foreach ($related as $id) {
                    $alternatives[ucfirst(ProductKeywordQuery::phrase($models[$id]['label']))] = true;
                }
            }

            $match = match (true) {
                $query->intent === 'database_relationships' => false,
                $query->intent === 'authentication' => $this->authRoute($query->scope, $routeWords),
                $entities !== [] => array_intersect($entities, $related) !== [],
                $genericSubmission => ! $account && $mutates && $related !== [] && $this->persists($body),
                $query->topics !== [] => array_intersect($query->topics, $routeWords) !== []
                    && array_intersect($query->topics, UnderstandProductQuery::words((string) $route->action)) !== [],
                default => false,
            };
            if (! $match || ($query->intent === 'workflow' && ! $mutates)) {
                continue;
            }
            if ($genericSubmission) {
                foreach ($related as $id) {
                    $inferred[$id] = true;
                }
            }
            if ($query->scope === 'review' && ! preg_match('/^(PUT|PATCH|DELETE)$/', $route->method)
                && ! str_contains(implode(' ', $routeWords), 'review')) {
                continue;
            }
            if ($query->intent === 'authorization' && ! $this->authorizes($body) && ! $permission) {
                continue;
            }

            $matchedRoutes[] = [$route, $method, $handler, $permission];
        }

        $rejected = [];
        foreach ($lexical as $candidate) {
            if ($query->intent === 'workflow' && $this->sorting($byId[$candidate['chunk_id']]->content)) {
                $rejected[] = ['chunk_id' => $candidate['chunk_id'], 'reason' => 'sorting_without_workflow_link'];
            }
        }
        if ($genericSubmission) {
            $entities = array_keys($inferred);
        }
        $labels = array_map(fn (int $id): string => $models[$id]['label'], $entities);
        if ($query->intent === 'workflow' && $matchedRoutes === []) {
            foreach ($lexical as $candidate) {
                $id = $candidate['chunk_id'];
                if (! array_any($rejected, fn (array $row): bool => $row['chunk_id'] === $id)) {
                    $rejected[] = ['chunk_id' => $id, 'reason' => 'no_verified_link_to_workflow'];
                }
            }
            $choices = array_slice(array_keys($alternatives), 0, 4);

            return new SmartEvidence($query, [], $labels, $choices, $query->expected, rejected: $rejected,
                blocked: $query->topics === [] && count($choices) > 1 ? 'ambiguous' : 'no_evidence');
        }
        if (($query->intent === 'workflow' || $genericSubmission) && count($entities) > 1) {
            return new SmartEvidence($query, [], $labels, $labels, $query->expected, rejected: $rejected, blocked: 'ambiguous');
        }

        $ranked = $seedIds = [];
        foreach ($matchedRoutes as [$route, $method, $handler, $permission]) {
            $this->addRange($ranked, $byFile[(int) $route->code_file_id] ?? [], (int) $route->start_line, (int) $route->end_line,
                100, ['entry_point', ...($permission ? ['authorization'] : [])],
                'indexed route to controller action');
            $seedIds[(int) $method] = true;
            foreach ($handler as $chunk) {
                $code = $this->phpCode($chunk->content);
                $categories = ['implementation'];
                if ($this->persists($code)) {
                    $categories[] = 'persistence';
                }
                if ($this->authorizes($code)) {
                    $categories[] = 'authorization';
                }
                if (preg_match('~(?:->|::)\s*(?:validate|validated)\s*\(~i', $code) === 1) {
                    $categories[] = 'validation';
                }
                $this->add($ranked, $chunk, 120, $categories, 'controller action resolved by indexed route');
            }
        }

        if ($seedIds !== [] && $query->intent === 'workflow') {
            $this->addAsync($ranked, $scope, $seedIds, $bySymbol, $byFile);
        }
        if ($query->intent === 'database_relationships' && $entities !== []) {
            foreach (DB::table('laravel_model_relations')->where($scope)->whereIn('laravel_model_id', $entities)->orderBy('id')->get() as $relation) {
                $this->addRange($ranked, $byFile[(int) $relation->code_file_id] ?? [], (int) $relation->start_line,
                    (int) $relation->end_line, 110, ['relationship', 'implementation'], 'indexed model relationship');
            }
        }
        foreach ($lexical as $candidate) {
            $chunk = $byId[$candidate['chunk_id']];
            $code = $query->intent === 'data_flow' && $chunk->codeFile->language === 'PHP' ? $this->phpCode($chunk->content) : '';
            if ($code !== '' && $this->persists($code)
                && array_any($entities, fn (int $id): bool => $this->references($models[$id]['label'], $code))) {
                $this->add($ranked, $chunk, 105, ['implementation', 'persistence'], 'write references resolved entity');
            } elseif (isset($ranked[$candidate['chunk_id']])) {
                $boost = min(15, max(0, $candidate['score'] ?? 0));
                $ranked[$candidate['chunk_id']]['reasons'][] = $candidate['reason'].' (+'.$boost.')';
                $ranked[$candidate['chunk_id']]['score'] += $boost;
            }
        }

        $expected = $query->expected;
        if ($query->intent === 'workflow' && $query->scope !== 'async') {
            foreach (['validation', 'persistence', 'dispatch', 'async'] as $category) {
                if (array_any($ranked, fn (array $row): bool => in_array($category, $row['categories'], true))) {
                    $expected[] = $category;
                }
            }
        }
        if ($query->intent === 'workflow') {
            foreach ($lexical as $candidate) {
                $id = $candidate['chunk_id'];
                if (! isset($ranked[$id]) && ! array_any($rejected, fn (array $row): bool => $row['chunk_id'] === $id)) {
                    $rejected[] = ['chunk_id' => $id, 'reason' => 'no_verified_link_to_workflow'];
                }
            }
        }

        return $this->finish($query, $ranked, $labels, $expected, $rejected);
    }

    /**
     * @param  array{project_id:int,project_revision_id:int}  $scope
     * @return array<int,array{label:string,words:list<string>,symbol:int}>
     */
    private function models(array $scope): array
    {
        $rows = DB::table('laravel_models as model')->join('code_symbols as symbol', 'symbol.id', '=', 'model.code_symbol_id')
            ->where('model.project_id', $scope['project_id'])->where('model.project_revision_id', $scope['project_revision_id'])
            ->orderBy('symbol.qualified_name')->get(['model.id', 'model.table_name', 'symbol.name', 'model.code_symbol_id']);
        $models = [];
        foreach ($rows as $row) {
            $models[(int) $row->id] = ['label' => $row->name, 'words' => UnderstandProductQuery::words($row->name.' '.$row->table_name), 'symbol' => (int) $row->code_symbol_id];
        }

        return $models;
    }

    /** @param array<int,array{label:string,words:list<string>,symbol:int}> $models
     * @return list<int>
     */
    private function matchEntities(array $models, ProductQuery $query): array
    {
        $scores = [];
        foreach ($models as $id => $model) {
            $count = count(array_intersect($model['words'], $query->topics));
            if ($count > 0) {
                $scores[$id] = $count;
            }
        }
        if ($scores === []) {
            return [];
        }
        $max = max($scores);

        return array_slice(array_keys(array_filter($scores, fn (int $score): bool => $score === $max)), 0, 4);
    }

    private function references(string $label, string $content): bool
    {
        $name = preg_quote($label, '~');

        return preg_match('~\b'.$name.'\s*(?:::|\$)|\bnew\s+'.$name.'\b~', $content) === 1;
    }

    /** @param list<string> $words */
    private function authRoute(string $scope, array $words): bool
    {
        return match ($scope) {
            'registration' => array_intersect($words, ['register', 'registration', 'signup']) !== [],
            'login' => array_intersect($words, ['login', 'signin']) !== [],
            'password_recovery' => in_array('password', $words, true) && array_intersect($words, ['forgot', 'recover', 'reset']) !== [],
            default => false,
        };
    }

    private function persists(string $content): bool
    {
        return preg_match('~(?:::|->)\s*(?:create|update|save|insert|upsert|delete|updateOrCreate|firstOrCreate)\s*\(~i', $content) === 1;
    }

    private function authorizes(string $content): bool
    {
        return preg_match('~(?:->|::)\s*(?:authorize|allows|denies|can|cannot)\s*\(~i', $content) === 1;
    }

    private function sorting(string $content): bool
    {
        return preg_match('~(?:->|::)\s*(?:orderBy(?:Desc|Raw)?|sortBy(?:Desc)?|latest|oldest)\s*\(~i', $content) === 1
            && preg_match('~(?:->|::)\s*(?:orderBy(?:Desc|Raw)?|sortBy(?:Desc)?|latest|oldest)\s*\(~i', $this->phpCode($content)) === 1;
    }

    private function phpCode(string $fragment): string
    {
        $code = '';
        $fragment = str_starts_with(ltrim($fragment), '<?php') ? $fragment : '<?php '.$fragment;
        foreach (token_get_all($fragment) as $token) {
            $code .= is_string($token) ? $token : (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) ? ' ' : $token[1]);
        }

        return $code;
    }

    /**
     * @param  array<string,array{chunk:CodeChunk,score:int,categories:list<string>,reasons:list<string>}>  $ranked
     * @param  array{project_id:int,project_revision_id:int}  $scope
     * @param  array<int,true>  $seeds
     * @param  array<int,list<CodeChunk>>  $bySymbol
     * @param  array<int,list<CodeChunk>>  $byFile
     */
    private function addAsync(array &$ranked, array $scope, array $seeds, array $bySymbol, array $byFile): void
    {
        $edges = DB::table('code_relations')->where($scope)->whereIn('type', ['dispatches', 'handles'])
            ->whereNotNull('to_symbol_id')->orderBy('id')->get();
        $targets = [];
        $addTarget = function (int $id, int $score, string $reason, bool $handler = true) use (&$ranked, $bySymbol): void {
            foreach ($bySymbol[$id] ?? [] as $chunk) {
                $this->add($ranked, $chunk, $score, $handler ? ['async', 'implementation'] : ['implementation'], $reason);
            }
        };
        foreach ($edges as $edge) {
            if ($edge->type !== 'dispatches' || ! isset($seeds[(int) $edge->from_symbol_id])) {
                continue;
            }
            $targets[(int) $edge->to_symbol_id] = true;
            $this->addRange($ranked, $byFile[(int) $edge->code_file_id] ?? [], (int) $edge->start_line, (int) $edge->end_line,
                115, ['dispatch'], 'indexed dispatch call');
            $addTarget((int) $edge->to_symbol_id, 74, 'indexed dispatched symbol', false);
        }
        foreach ($edges as $edge) {
            if ($edge->type === 'handles' && isset($targets[(int) $edge->to_symbol_id])) {
                $addTarget((int) $edge->from_symbol_id, 96, 'indexed event handler');
            }
        }
        foreach ($bySymbol as $id => $spans) {
            $symbol = $spans[0]->codeSymbol;
            if ($symbol?->kind === 'method' && isset($targets[(int) $symbol->parent_symbol_id]) && $symbol->name === 'handle') {
                $addTarget($id, 95, 'handle method of indexed dispatched symbol');
            }
        }
    }

    /**
     * @param  list<CodeChunk>  $chunks
     * @param  list<Candidate>  $lexical
     */
    private function lexical(ProductQuery $query, array $chunks, array $lexical): SmartEvidence
    {
        $ranked = [];
        $byId = [];
        foreach ($chunks as $chunk) {
            $byId[$this->chunks->id($chunk)] = $chunk;
        }
        $exact = $query->identifiers !== [];
        foreach ($lexical as $candidate) {
            $chunk = $byId[$candidate['chunk_id']];
            $configuration = str_starts_with($candidate['path'], 'config/');
            $anchored = str_starts_with($candidate['reason'], 'keyword v2: exact');
            if (($exact && ! $anchored) || ($query->intent === 'configuration' && ! $configuration && ! $anchored)) {
                continue;
            }
            $this->add($ranked, $chunk, $candidate['score'] ?? 0,
                [$configuration ? 'configuration' : 'implementation', ...($anchored ? ['implementation'] : [])], $candidate['reason']);
        }

        return $this->finish($query, $ranked, [], $query->expected, []);
    }

    /**
     * @param  array<string,array{chunk:CodeChunk,score:int,categories:list<string>,reasons:list<string>}>  $ranked
     * @param  list<CodeChunk>  $chunks
     * @param  list<string>  $categories
     */
    private function addRange(array &$ranked, array $chunks, int $start, int $end, int $score, array $categories, string $reason): void
    {
        foreach ($chunks as $chunk) {
            if ($start > 0 && $end >= $start && $chunk->start_line <= $end && $chunk->end_line >= $start) {
                $this->add($ranked, $chunk, $score, $categories, $reason);
            }
        }
    }

    /** @param array<string,array{chunk:CodeChunk,score:int,categories:list<string>,reasons:list<string>}> $ranked
     * @param  list<string>  $categories
     */
    private function add(array &$ranked, CodeChunk $chunk, int $score, array $categories, string $reason): void
    {
        $id = $this->chunks->id($chunk);
        $existing = $ranked[$id] ?? ['score' => 0, 'categories' => [], 'reasons' => []];
        $ranked[$id] = ['chunk' => $chunk, 'score' => max($score, $existing['score']),
            'categories' => array_values(array_unique([...$existing['categories'], ...$categories])),
            'reasons' => array_values(array_unique([...$existing['reasons'], $reason.' (base '.$score.')']))];
    }

    /** @param array<string,array{chunk:CodeChunk,score:int,categories:list<string>,reasons:list<string>}> $ranked
     * @param  list<string>  $entities
     * @param  list<string>  $expected
     * @param  list<array{chunk_id:string,reason:string}>  $rejected
     */
    private function finish(ProductQuery $query, array $ranked, array $entities, array $expected, array $rejected): SmartEvidence
    {
        uasort($ranked, fn (array $a, array $b): int => ($b['score'] <=> $a['score'])
            ?: ($this->chunks->order($a['chunk']) <=> $this->chunks->order($b['chunk'])));
        $candidates = $categories = [];
        foreach (array_slice($ranked, 0, self::LIMIT, true) as $id => $row) {
            $candidates[] = $this->chunks->candidate($row['chunk'], count($candidates) + 1, $row['score'], implode('; ', $row['reasons']));
            $categories[$id] = $row['categories'];
        }

        return new SmartEvidence($query, $candidates, $entities, [], array_values(array_unique($expected)), $categories, $rejected);
    }
}
