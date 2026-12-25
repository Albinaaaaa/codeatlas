<?php

namespace App\CodeRetrieval;

use Illuminate\Support\Str;

final readonly class UnderstandProductQuery
{
    private const ALIASES = [
        'заявка' => 'application', 'заявки' => 'application', 'заявку' => 'application', 'заявок' => 'application', 'заявкою' => 'application',
        'грант' => 'grant', 'гранту' => 'grant', 'замовлення' => 'order', 'замовлень' => 'order', 'товар' => 'inventory',
        'користувача' => 'user', 'користувач' => 'user', 'подання' => 'submission', 'створення' => 'creation',
        'розглядає' => 'review', 'розгляд' => 'review', 'рішення' => 'decision', 'схвалення' => 'approval',
        'дозвіл' => 'permission', 'перевіряють' => 'check', 'черга' => 'queue', 'слухач' => 'listener',
        'подію' => 'event', 'подія' => 'event', 'події' => 'event', 'обробляються' => 'process', 'обробляється' => 'process',
        'оброблюється' => 'process', 'працює' => 'work', 'реагує' => 'respond', 'відбувається' => 'happen',
        'проходить' => 'workflow', 'після' => 'after', 'адміністратор' => 'admin', 'резервує' => 'reserve',
        'відсортовані' => 'sort', 'сортування' => 'sort', 'записи' => 'record', 'датою' => 'date',
        'зареєструвати' => 'register', 'реєстрація' => 'register', 'вхід' => 'login',
        'відновити' => 'recover', 'відновлення' => 'recover', 'пароль' => 'password',
        'автентифікація' => 'authentication', 'авторизація' => 'authorization',
        'processing' => 'process', 'processed' => 'process', 'processes' => 'process',
        'submitting' => 'submission', 'submitted' => 'submission', 'submissions' => 'submission',
        'happens' => 'happen', 'works' => 'work', 'queued' => 'queue', 'ordered' => 'sort', 'sorted' => 'sort',
        'saved' => 'save', 'stored' => 'store', 'forgotten' => 'forgot', 'grants' => 'grant',
    ];

    private const OPERATIONS = [
        'after', 'approval', 'approve', 'approved', 'authenticate', 'authentication', 'authorization',
        'background', 'business', 'check', 'create', 'creation', 'credential', 'date', 'database', 'decision',
        'describe', 'detail', 'do', 'event', 'explain', 'find', 'flow', 'follow', 'forgot', 'handle', 'happen',
        'here', 'inventory', 'job', 'lifecycle', 'link', 'listener', 'listen', 'login', 'new', 'password',
        'permission', 'persistence', 'placement', 'process', 'queue', 'record', 'recover', 'register',
        'reject', 'rejected', 'reserve', 'reservation', 'reset', 'respond', 'review', 'route', 'save', 'send',
        'sign', 'someone', 'sort', 'status', 'step', 'store', 'submission', 'tell', 'through', 'validate',
        'validation', 'walk', 'work', 'workflow', 'write', 'written', 'admin', 'up', 'related', 'relationship',
        'request', 'requested', 'recurring', 'звідки', 'чи', 'порядок', 'відбувався',
    ];

    public function __construct(private ProductKeywordQuery $keywords) {}

    public function analyze(string $question): ProductQuery
    {
        $normalized = $this->keywords->normalize($question);
        $terms = self::words(implode(' ', $normalized['terms']));
        $identifiers = array_values(array_filter($normalized['atoms'], fn (string $value): bool => preg_match('~::|\\\\|^/|[.][a-z][a-z0-9]*$~', $value) === 1));
        preg_match_all('/\b(?:[A-Z][a-z0-9]+){2,}\b/', $question, $names);
        $identifiers = array_values(array_unique([...$identifiers, ...array_map(ProductKeywordQuery::fold(...), $names[0])]));
        $phrase = ProductKeywordQuery::phrase($question);
        $flow = $this->has($terms, ['workflow', 'flow', 'process', 'lifecycle', 'placement', 'submission', 'review', 'decision', 'approval', 'approved', 'rejected']);
        $scope = match (true) {
            $this->has($terms, ['password']) && $this->has($terms, ['forgot', 'recover', 'reset']) => 'password_recovery',
            $this->has($terms, ['register', 'registration', 'signup']) || str_contains($phrase, 'sign up') => 'registration',
            $this->has($terms, ['login', 'auth', 'authentication', 'authenticate']) || str_contains($phrase, 'sign in') => 'login',
            $this->has($terms, ['sort']) || $this->has($normalized['atoms'], ['orderby', 'orderbydesc', 'orderbyraw', 'sortby']) => 'sorting',
            $this->has($terms, ['job', 'queue', 'event', 'listener', 'listen', 'listens']) => 'async',
            $this->has($terms, ['review', 'approved', 'approval', 'rejected']) => 'review',
            default => 'repository',
        };
        $intent = match (true) {
            $identifiers !== [] && $this->has($terms, ['config', 'configuration']) => 'configuration',
            $this->has($terms, ['dependency', 'depend', 'interface']) => 'dependency',
            $identifiers !== [] => 'exact',
            $this->has($terms, ['permission', 'authorization', 'policy', 'authorize']) => 'authorization',
            in_array($scope, ['login', 'registration', 'password_recovery'], true) => 'authentication',
            $scope === 'sorting' => 'implementation',
            $this->has($terms, ['relationship', 'related', 'belong']) => 'database_relationships',
            $this->has($terms, ['architecture', 'overview', 'structure']) => 'architecture',
            $this->has($terms, ['configuration', 'config', 'setting']) => 'configuration',
            $scope === 'async' => 'workflow',
            $this->has($terms, ['database']) && $this->has($terms, ['save', 'store', 'persist', 'write']) => 'data_flow',
            $flow => 'workflow',
            $this->has($terms, ['save', 'store', 'persist', 'written', 'write', 'database']) => 'data_flow',
            $terms === [] => 'unknown',
            default => 'implementation',
        };
        $expected = match ($intent) {
            'workflow' => $scope === 'async' ? ['implementation', 'async'] : ['entry_point', 'implementation'],
            'authorization' => ['authorization'],
            'data_flow' => ['persistence'],
            'authentication' => ['implementation'],
            'database_relationships' => ['relationship'],
            'configuration' => ['configuration'],
            default => ['implementation'],
        };

        return new ProductQuery($question, $intent, $terms, array_values(array_diff($terms, self::OPERATIONS)), $identifiers, $scope, $expected);
    }

    /** @return list<string> */
    public static function words(string $value): array
    {
        $words = explode(' ', ProductKeywordQuery::phrase($value));

        return array_values(array_unique(array_filter(array_map(fn (string $word): string => self::ALIASES[$word]
            ?? (preg_match('/^[a-z]+$/', $word) === 1 && strlen($word) > 3 ? Str::singular($word) : $word), $words))));
    }

    /** @param list<string> $terms
     * @param  list<string>  $options
     */
    private function has(array $terms, array $options): bool
    {
        return array_intersect($terms, $options) !== [];
    }
}
