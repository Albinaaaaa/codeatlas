<?php

return [
    'local_source_enabled' => env('CODEATLAS_LOCAL_SOURCE_ENABLED', false),
    'local_source_root' => env('CODEATLAS_LOCAL_SOURCE_ROOT'),

    'github_import' => [
        'archive_bytes' => (int) env('GITHUB_IMPORT_ARCHIVE_BYTES', 33554432),
        'expanded_bytes' => (int) env('GITHUB_IMPORT_EXPANDED_BYTES', 134217728),
        'temporary_bytes' => (int) env('GITHUB_IMPORT_TEMPORARY_BYTES', 67108864),
        'entries' => (int) env('GITHUB_IMPORT_ENTRIES', 10000),
        'path_bytes' => (int) env('GITHUB_IMPORT_PATH_BYTES', 240),
        'seconds' => (int) env('GITHUB_IMPORT_SECONDS', 45),
    ],

    'ask' => [
        'default_retrieval_method' => 'keyword',
        'keyword_v2' => (bool) env('CODEATLAS_ASK_KEYWORD_V2', false),
        'product_chunking_v2' => (bool) env('CODEATLAS_ASK_PRODUCT_CHUNKING_V2', false),
        'smart_retrieval' => (bool) env('CODEATLAS_ASK_SMART_RETRIEVAL', false),
    ],

    'repository_scan' => [
        'max_file_size' => (int) env('CODEATLAS_SCAN_MAX_FILE_SIZE', 1_048_576),
        'max_files' => (int) env('CODEATLAS_SCAN_MAX_FILES', 20_000),
        'max_entries' => (int) env('CODEATLAS_SCAN_MAX_ENTRIES', 100_000),
        'max_total_size' => (int) env('CODEATLAS_SCAN_MAX_TOTAL_SIZE', 104_857_600),
    ],
];
