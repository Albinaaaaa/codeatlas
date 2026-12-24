<?php

namespace Tests\Unit;

use App\CodeRetrieval\ProductKeywordQuery;
use PHPUnit\Framework\TestCase;

final class ProductKeywordQueryTest extends TestCase
{
    public function test_preserves_identifiers_and_splits_their_components(): void
    {
        $query = (new ProductKeywordQuery)->normalize('Де \App\Http\PaymentController::chargeOrder reads invoice_after_capture in app/Http/PaymentController.php and POST /orders/active?');
        foreach (['app\http\paymentcontroller::chargeorder', 'invoice_after_capture', 'app/http/paymentcontroller.php', 'post', '/orders/active'] as $atom) {
            $this->assertContains($atom, $query['atoms']);
        }
        foreach (['payment', 'charge', 'order', 'invoice', 'capture'] as $term) {
            $this->assertContains($term, $query['terms']);
        }
        $this->assertNotContains('and', $query['terms']);
    }

    public function test_bilingual_expansion_is_bounded_and_preserves_literal_terms(): void
    {
        $normalizer = new ProductKeywordQuery;
        $question = 'Реєстрація, автентифікація, авторизація, проміжне ПЗ, завдання, події, замовлення';
        $query = $normalizer->normalize($question);

        $this->assertContains('реєстрація', $query['terms']);
        $this->assertContains('signup', array_merge(...$query['expansions']));
        $this->assertCount(4, $query['expansions']);
        foreach ($query['expansions'] as $group) {
            $this->assertLessThanOrEqual(8, count($group));
        }
        $this->assertSame($query, $normalizer->normalize($question));
        $this->assertSame([], $normalizer->normalize('Kafka partition tombstones')['expansions']);
    }
}
