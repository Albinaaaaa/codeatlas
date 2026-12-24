<?php

namespace App\CodeRetrieval;

final class ProductKeywordQuery
{
    private const COMMON = [
        'a', 'an', 'and', 'are', 'can', 'class', 'code', 'do', 'does', 'file', 'for', 'from', 'how', 'in',
        'is', 'it', 'me', 'method', 'of', 'on', 'php', 'show', 'the', 'this', 'to', 'use', 'what', 'where',
        'which', 'who', 'with', 'app', 'http', 'controller', 'controllers', 'get', 'post', 'put', 'patch',
        'delete', 'head', 'options',
        'або', 'в', 'від', 'де', 'для', 'до', 'з', 'за', 'і', 'на', 'та', 'у', 'що', 'як', 'яка', 'яке', 'який',
    ];

    // Related terms are deliberately weaker than literal evidence. Each matching row contributes once.
    private const TERMINOLOGY = [
        ['authentication', 'auth', 'login', 'sign in', 'signin', 'автентифікація', 'аутентифікація', 'вхід'],
        ['registration', 'register', 'sign up', 'signup', 'new account', 'create account', 'реєстрація', 'реєструється', 'зареєструватися'],
        ['authorization', 'authorize', 'permission', 'policy', 'gate', 'авторизація', 'дозвіл', 'дозволи'],
        ['middleware', 'проміжне пз', 'міжпрограмне забезпечення'],
        ['jobs', 'job', 'queue', 'background jobs', 'завдання', 'черга', 'черзі'],
        ['event', 'events', 'listener', 'подія', 'події', 'слухач'],
        ['order', 'orders', 'замовлення', 'замовлень', 'замовленнями'],
        ['relationship', 'relationships', 'belongs to', 'has many', "зв'язки моделей", "зв'язок"],
    ];

    /** @return array{atoms:list<string>, terms:list<string>, expansions:list<list<string>>} */
    public function normalize(string $question): array
    {
        preg_match_all('~[\\\\/]?[\p{L}\p{N}_]+(?:(?:::|[\\\\/.\-])[\p{L}\p{N}_]+)*~u', $question, $matches);
        $atoms = array_slice(array_values(array_unique(array_map(self::fold(...), $matches[0]))), 0, 64);
        $text = self::phrase($question);
        $terms = array_slice(array_values(array_diff(explode(' ', $text), self::COMMON, [''])), 0, 64);
        $terms = array_values(array_unique($terms));
        $expansions = [];
        foreach (self::TERMINOLOGY as $group) {
            $aliases = array_unique(array_map(self::phrase(...), $group));
            $remaining = array_values(array_filter($aliases, fn ($alias) => ! self::contains($text, $alias)));
            if (count($remaining) < count($aliases) && $remaining !== []) {
                $expansions[] = array_slice($remaining, 0, 8);
                if (count($expansions) === 4) {
                    break;
                }
            }
        }

        return ['atoms' => $atoms, 'terms' => $terms, 'expansions' => $expansions];
    }

    public static function fold(string $text): string
    {
        return mb_strtolower(ltrim($text, '\\'), 'UTF-8');
    }

    public static function phrase(string $text): string
    {
        $text = preg_replace('/(\p{Lu})(\p{Lu}\p{Ll})/u', '$1 $2', $text) ?? $text;
        $text = preg_replace('/([\p{Ll}\p{N}])(\p{Lu})/u', '$1 $2', $text) ?? $text;

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::fold($text)) ?? '');
    }

    public static function contains(string $text, string $term): bool
    {
        return $term !== '' && str_contains(' '.$text.' ', ' '.$term.' ');
    }
}
