<?php

namespace App\CodeRetrieval;

/** @phpstan-import-type Candidate from RetrievalStrategy */
final readonly class SmartEvidence
{
    /**
     * @param  list<Candidate>  $candidates
     * @param  list<string>  $entities
     * @param  list<string>  $alternatives
     * @param  list<string>  $expected
     * @param  array<string,list<string>>  $categories
     * @param  list<array{chunk_id:string,reason:string}>  $rejected
     */
    public function __construct(
        public ProductQuery $query,
        public array $candidates,
        public array $entities,
        public array $alternatives,
        public array $expected,
        public array $categories = [],
        public array $rejected = [],
        public ?string $blocked = null,
    ) {}

    /**
     * @param  list<Candidate>  $selected
     * @return array{status:string,intent:string,entities:list<string>,alternatives:list<string>,missing:list<string>}
     */
    public function assess(array $selected): array
    {
        $present = [];
        foreach ($selected as $chunk) {
            array_push($present, ...($this->categories[$chunk['chunk_id']] ?? []));
        }
        $missing = array_values(array_diff($this->expected, $present));

        return ['status' => $this->blocked ?? ($selected === [] ? 'no_evidence' : ($missing === [] ? 'sufficient' : 'partial')),
            'intent' => $this->query->intent, 'entities' => $this->entities, 'alternatives' => $this->alternatives, 'missing' => $missing];
    }
}
