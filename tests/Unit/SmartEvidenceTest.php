<?php

namespace Tests\Unit;

use App\CodeRetrieval\ProductKeywordQuery;
use App\CodeRetrieval\SmartEvidence;
use App\CodeRetrieval\UnderstandProductQuery;
use PHPUnit\Framework\TestCase;

final class SmartEvidenceTest extends TestCase
{
    public function test_only_ranges_selected_for_the_prompt_can_satisfy_a_workflow(): void
    {
        $query = (new UnderstandProductQuery(new ProductKeywordQuery))->analyze('How are orders processed?');
        $entry = ['chunk_id' => 'route', 'revision_id' => 1, 'revision_identifier' => 'test', 'path' => 'routes/web.php',
            'start_line' => 1, 'end_line' => 1, 'rank' => 1, 'score' => 100, 'reason' => 'route'];
        $action = [...$entry, 'chunk_id' => 'handler', 'path' => 'app/Handler.php', 'rank' => 2];
        $result = new SmartEvidence($query, [$entry, $action], ['Order'], [], $query->expected,
            ['route' => ['entry_point'], 'handler' => ['implementation']]);

        $this->assertSame('no_evidence', $result->assess([])['status']);
        $this->assertSame('partial', $result->assess([$action])['status']);
        $this->assertSame(['entry_point'], $result->assess([$action])['missing']);
        $this->assertSame('sufficient', $result->assess([$entry, $action])['status']);
    }
}
