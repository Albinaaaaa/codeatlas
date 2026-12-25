<?php

namespace Tests\Feature\RepositoryAnalysis;

use App\CodeRetrieval\ProductKeywordRetrieval;
use App\CodeRetrieval\ProductRetrievalBenchmark;
use Tests\Concerns\ResearchFixture;
use Tests\RefreshDatabase;
use Tests\TestCase;

final class ProductRetrievalBenchmarkTest extends TestCase
{
    use RefreshDatabase, ResearchFixture;

    public function test_diagnostic_baseline_and_product_keyword_regressions(): void
    {
        $report = app(ProductRetrievalBenchmark::class)->run('diagnostic', '', true, compareChunking: true);
        $this->assertSame([], $report['audit_mismatches']);
        $cases = $report['cases'];

        foreach (['O4', 'S1'] as $id) {
            $this->assertSame([], $cases[$id]['methods']['keyword']['candidates']);
            $this->assertNotEmpty($cases[$id]['methods']['keyword_v2']['groq']['selected']);
            $this->assertGreaterThan(0, $cases[$id]['methods']['keyword_v2']['groq']['metrics']['context_coverage']);
        }
        $config = $cases['S10']['methods']['keyword_v2']['candidates'];
        $this->assertContains('config/settlement.php', array_column(array_slice($config, 0, 5), 'path'));
        $this->assertSame(1.0, $cases['O1']['methods']['keyword_v2']['groq']['metrics']['context_coverage']);
        foreach (['S7', 'S8', 'S9', 'S12'] as $id) {
            $this->assertLessThan(1.0, $cases[$id]['methods']['keyword_v2']['groq']['metrics']['context_coverage']);
            $this->assertSame(1.0, $cases[$id]['methods']['keyword_v2_product_chunks']['groq']['metrics']['context_coverage']);
        }
        foreach ($cases as $case) {
            $this->assertLessThanOrEqual(ProductKeywordRetrieval::MAX_CANDIDATES, count($case['methods']['keyword_v2']['candidates']));
        }
    }

    public function test_product_keyword_order_no_match_and_revision_isolation(): void
    {
        $this->fakeResearchStorage();
        $first = $this->researchFixture()['revision'];
        $second = $this->researchFixture()['revision'];
        $strategy = app(ProductKeywordRetrieval::class);

        $matches = $strategy->retrieve($first->id, 'answer.php answer');
        $this->assertNotEmpty($matches);
        $this->assertSame($matches, $strategy->retrieve($first->id, 'answer.php answer'));
        $this->assertSame([$first->id], array_values(array_unique(array_column($matches, 'revision_id'))));
        $this->assertSame([$second->id], array_values(array_unique(array_column($strategy->retrieve($second->id, 'answer.php'), 'revision_id'))));
        $this->assertSame([], $strategy->retrieve($first->id, 'Kafka partition tombstones'));
    }

    public function test_smart_workflow_benchmark_distinguishes_real_orders_from_sorting_and_other_domains(): void
    {
        $report = app(ProductRetrievalBenchmark::class)->run('all', '', true, workflow: true);
        $cases = $report['cases'];
        $this->assertCount(40, $cases);
        foreach (['ollama', 'groq'] as $provider) {
            $smart = fn (string $id): array => $cases[$id]['methods']['smart'][$provider];
            $this->assertSame(1.0, $smart('A')['metrics']['outbound_coverage']);
            $this->assertSame('no_evidence', $smart('B')['assessment']['status']);
            $this->assertContains('Grant application', $smart('B')['assessment']['alternatives']);
            $this->assertSame([], $smart('B')['selected']);
            $this->assertSame('ambiguous', $smart('E')['assessment']['status']);
            $this->assertSame(1.0, $smart('D')['metrics']['outbound_coverage']);
            foreach (['C1', 'C2', 'C3', 'C4', 'C5', 'C6'] as $id) {
                $this->assertSame(1.0, $smart($id)['metrics']['outbound_coverage'], $id);
            }
        }
    }
}
