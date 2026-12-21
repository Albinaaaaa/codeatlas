<?php

return [
    'default_model' => 'qwen2.5-coder:1.5b',
    'models' => [
        'qwen2.5-coder:1.5b' => ['provider' => 'ollama', 'model' => 'qwen2.5-coder:1.5b', 'name' => 'Qwen2.5-Coder 1.5B'],
        'qwen2.5-coder:7b' => ['provider' => 'ollama', 'model' => 'qwen2.5-coder:7b', 'name' => 'Qwen2.5-Coder 7B'],
        'qwen2.5-coder:14b' => ['provider' => 'ollama', 'model' => 'qwen2.5-coder:14b', 'name' => 'Qwen2.5-Coder 14B'],
    ],
    'providers' => [
        'ollama' => [
            'execution' => 'local',
            'description_key' => 'ask.model_ollama_description',
            'generation_options' => ['temperature', 'seed', 'top_k', 'top_p', 'repeat_penalty'],
        ],
    ],
];
