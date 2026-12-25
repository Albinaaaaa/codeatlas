<?php

namespace App\CodeRetrieval;

final readonly class ProductQuery
{
    /**
     * @param  list<string>  $terms
     * @param  list<string>  $topics
     * @param  list<string>  $identifiers
     * @param  list<string>  $expected
     */
    public function __construct(
        public string $original,
        public string $intent,
        public array $terms,
        public array $topics,
        public array $identifiers,
        public string $scope,
        public array $expected,
    ) {}
}
