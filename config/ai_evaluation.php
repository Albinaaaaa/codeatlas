<?php

return [
    // Independent from the frozen thesis inference protocol. No model is downloaded automatically.
    'provider' => env('AI_JUDGE_PROVIDER', 'ollama'),
    'model' => env('AI_JUDGE_MODEL', ''),
    'url' => env('AI_JUDGE_URL', 'http://ollama:11434'),
    'api_key' => env('AI_JUDGE_API_KEY'),
    'timeout' => (int) env('AI_JUDGE_TIMEOUT', 300),
    'max_output_tokens' => (int) env('AI_JUDGE_MAX_OUTPUT_TOKENS', 2048),
    'context_window' => (int) env('AI_JUDGE_CONTEXT_WINDOW', 32768),
    'max_input_bytes' => (int) env('AI_JUDGE_MAX_INPUT_BYTES', 60000),
    'concurrency' => (int) env('AI_JUDGE_CONCURRENCY', 1),
    'requests_per_minute' => (int) env('AI_JUDGE_REQUESTS_PER_MINUTE', 6),
    'max_attempts' => (int) env('AI_JUDGE_MAX_ATTEMPTS', 3),
    // Optional estimates in USD per million tokens; null means unknown, never zero.
    'input_price' => env('AI_JUDGE_INPUT_USD_PER_MILLION'),
    'output_price' => env('AI_JUDGE_OUTPUT_USD_PER_MILLION'),
];
