<?php

return [

    'github' => [
        'id' => env('GITHUB_APP_ID'),
        'slug' => env('GITHUB_APP_SLUG'),
        'client_id' => env('GITHUB_APP_CLIENT_ID'),
        'client_secret' => env('GITHUB_APP_CLIENT_SECRET'),
        'private_key_path' => env('GITHUB_APP_PRIVATE_KEY_PATH'),
        'callback_url' => env('GITHUB_APP_CALLBACK_URL'),
    ],

    'ollama' => [
        'url' => env('OLLAMA_URL', 'http://127.0.0.1:11434'),
        'lock_store' => env('OLLAMA_LOCK_STORE', env('CACHE_STORE', 'redis')),
        'lock_wait_seconds' => env('OLLAMA_LOCK_WAIT_SECONDS'),
        'interactive_lock_wait_seconds' => (int) env('OLLAMA_INTERACTIVE_LOCK_WAIT_SECONDS', 15),
    ],

    'groq' => [
        'enabled' => (bool) env('GROQ_ENABLED', false),
        'allow_all' => (bool) env('GROQ_ALLOW_ALL', false),
        'key' => env('GROQ_API_KEY'),
        'preview_enabled' => (bool) env('GROQ_QWEN_PREVIEW_ENABLED', false),
        'user_ids' => array_map('trim', explode(',', (string) env('GROQ_PILOT_USER_IDS', ''))),
        'project_ids' => array_map('trim', explode(',', (string) env('GROQ_PILOT_PROJECT_IDS', ''))),
        'connect_timeout_seconds' => (int) env('GROQ_CONNECT_TIMEOUT_SECONDS', 5),
        'timeout_seconds' => (int) env('GROQ_TIMEOUT_SECONDS', 60),
        'user_daily_requests' => (int) env('GROQ_USER_DAILY_REQUESTS', 10),
        'global_daily_requests' => (int) env('GROQ_GLOBAL_DAILY_REQUESTS', 20),
        'global_daily_reserved_tokens' => (int) env('GROQ_GLOBAL_DAILY_RESERVED_TOKENS', 140000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
