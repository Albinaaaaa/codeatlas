<?php

return [
    'default_model' => 'qwen2.5-coder:1.5b',
    'models' => [
        'qwen2.5-coder:1.5b' => ['provider' => 'ollama', 'model' => 'qwen2.5-coder:1.5b', 'name' => 'Qwen2.5-Coder 1.5B'],
        'qwen2.5-coder:7b' => ['provider' => 'ollama', 'model' => 'qwen2.5-coder:7b', 'name' => 'Qwen2.5-Coder 7B'],
        'qwen2.5-coder:14b' => ['provider' => 'ollama', 'model' => 'qwen2.5-coder:14b', 'name' => 'Qwen2.5-Coder 14B'],
        'openai/gpt-oss-20b' => [
            'provider' => 'groq', 'model' => 'openai/gpt-oss-20b', 'name' => 'GPT-OSS 20B',
            'description_key' => 'ask.groq_20b', 'parameter_count' => 21_000_000_000,
            'native_context' => 131_072, 'native_output' => 65_536, 'preview' => false,
        ],
        'openai/gpt-oss-120b' => [
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'name' => 'GPT-OSS 120B',
            'description_key' => 'ask.groq_120b', 'parameter_count' => 117_000_000_000,
            'native_context' => 131_072, 'native_output' => 65_536, 'preview' => false,
        ],
        'qwen/qwen3.8-27b' => [
            'provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'name' => 'Qwen 3.8 27B',
            'description_key' => 'ask.groq_qwen', 'parameter_count' => 27_000_000_000,
            'native_context' => 131_072, 'native_output' => 16_384, 'preview' => true,
        ],
    ],
    'providers' => [
        'ollama' => [
            'execution' => 'local',
            'description_key' => 'ask.model_ollama_description',
            'generation_options' => ['temperature', 'seed', 'top_k', 'top_p', 'repeat_penalty'],
        ],
        'groq' => [
            'execution' => 'cloud',
            'description_key' => 'ask.groq_20b',
            'generation_options' => [],
        ],
    ],
];
