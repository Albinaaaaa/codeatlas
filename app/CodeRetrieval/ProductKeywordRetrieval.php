<?php

namespace App\CodeRetrieval;

use App\CodeChunking\ChunkingProfile;
use App\Models\CodeChunk;

/** @phpstan-import-type Candidate from RetrievalStrategy */
final readonly class ProductKeywordRetrieval implements RetrievalStrategy
{
    public const MAX_CANDIDATES = 40;

    public function __construct(
        private RevisionChunks $chunks,
        private ProductKeywordQuery $normalizer,
    ) {}

    /** @return list<Candidate> */
    public function retrieve(int $revisionId, string $question, ChunkingProfile $profile = ChunkingProfile::PhpLines): array
    {
        return $this->rank($this->chunks->load($revisionId, $question, $profile), $question);
    }

    /** @param list<CodeChunk> $chunks
     * @return list<Candidate>
     */
    public function rank(array $chunks, string $question): array
    {
        $query = $this->normalizer->normalize($question);
        $ranked = [];
        foreach ($chunks as $chunk) {
            if (preg_match('/[\p{L}\p{N}]/u', $chunk->content) !== 1) {
                continue;
            }
            [$score, $reason] = $this->score($chunk, $query);
            if ($score > 0) {
                $ranked[$this->chunks->id($chunk)] ??= ['chunk' => $chunk, 'score' => $score, 'reason' => $reason];
            }
        }
        $ranked = array_values($ranked);
        usort($ranked, fn ($first, $second) => ($second['score'] <=> $first['score'])
            ?: ($this->chunks->order($first['chunk']) <=> $this->chunks->order($second['chunk'])));

        $result = [];
        foreach (array_slice($ranked, 0, self::MAX_CANDIDATES) as $match) {
            $result[] = $this->chunks->candidate($match['chunk'], count($result) + 1, $match['score'], $match['reason']);
        }

        return $result;
    }

    /**
     * @param  array{atoms:list<string>,terms:list<string>,expansions:list<list<string>>}  $query
     * @return array{int,string}
     */
    private function score(CodeChunk $chunk, array $query): array
    {
        $path = ProductKeywordQuery::fold($chunk->codeFile->path);
        $metadata = $chunk->getAttribute('metadata');
        $name = is_array($metadata) && is_string($metadata['symbol_name'] ?? null)
            ? $metadata['symbol_name'] : ($chunk->codeSymbol->qualified_name ?? '');
        $symbol = ProductKeywordQuery::fold($name);
        $short = substr($symbol, (strrpos($symbol, '\\') ?: -1) + 1);
        $fields = array_map(ProductKeywordQuery::phrase(...), [$short, $path, $chunk->content]);
        [$anchored, $anchors] = $this->anchors($path, $symbol, $short, $chunk->content, $query['atoms']);

        $matched = [];
        $lexical = 0;
        foreach ($query['terms'] as $term) {
            $weight = $this->fieldWeight($fields, $term);
            if ($weight > 0) {
                $lexical += $weight;
                $matched[] = $term;
            }
        }
        $expanded = 0;
        foreach ($query['expansions'] as $group) {
            $weights = array_map(fn ($alias) => $this->fieldWeight($fields, $alias), $group);
            $expanded += min(3, max($weights));
        }
        $reason = array_filter([
            $anchors === [] ? null : 'exact '.implode(', ', $anchors),
            $matched === [] ? null : 'literal '.implode(', ', $matched),
            $expanded === 0 ? null : 'terminology expansion',
        ]);

        return [$anchored + min(30, $lexical) + $expanded, 'keyword v2: '.implode('; ', $reason)];
    }

    /** @param array{string,string,string} $fields */
    private function fieldWeight(array $fields, string $term): int
    {
        return match (true) {
            ProductKeywordQuery::contains($fields[0], $term) => 6,
            ProductKeywordQuery::contains($fields[1], $term) => 4,
            ProductKeywordQuery::contains($fields[2], $term) => 2,
            default => 0,
        };
    }

    /** @param list<string> $atoms
     * @return array{int,list<string>}
     */
    private function anchors(string $path, string $symbol, string $short, string $content, array $atoms): array
    {
        $weights = [];
        $http = array_intersect($atoms, ['get', 'post', 'put', 'patch', 'delete', 'head', 'options']);
        $fileStem = pathinfo($path, PATHINFO_FILENAME);
        foreach ($atoms as $atom) {
            if ($atom === $path) {
                $weights['path'] = 160;
            }
            if ($atom === $symbol || $atom === $short) {
                $weights['symbol'] = max($weights['symbol'] ?? 0, match (true) {
                    str_contains($atom, '\\') => 150,
                    str_contains($atom, '::') => 130,
                    default => 85,
                });
            }
            if (str_contains($atom, '::')) {
                $class = explode('::', $atom, 2)[0];
                $class = substr($class, (strrpos($class, '\\') ?: -1) + 1);
                if ($class === $fileStem) {
                    $weights['class file'] = 12;
                }
            }
            if (str_contains($atom, '_') || str_contains($atom, '.') || str_starts_with($atom, '/')) {
                $literal = preg_quote($atom, '~');
                if (preg_match('~([\'"])'.$literal.'\1~iu', $content) !== 1) {
                    continue;
                }
                if (str_starts_with($atom, '/')) {
                    $matchedVerb = array_any($http, fn ($verb) => preg_match('~\bRoute::'.$verb.'\s*\(\s*([\'"])'.$literal.'\1~iu', $content) === 1);
                    $weights['route path'] = max($weights['route path'] ?? 0, $matchedVerb ? 120 : 95);
                } else {
                    $weights['key literal'] = 100;
                }
            }
        }

        return [array_sum($weights), array_keys($weights)];
    }
}
