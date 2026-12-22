<?php

declare(strict_types=1);

return [
    'disk' => env('IMPORT_EXPORT_DISK', 'local'),

    // local to each worker; everything in it can be rebuilt
    'work_path' => storage_path('app/import-export'),

    'duckdb' => [
        'binary'          => env('DUCKDB_BINARY', '/usr/local/bin/duckdb'),
        'excel_extension' => env('DUCKDB_EXCEL_EXTENSION', '/usr/local/lib/duckdb/excel.duckdb_extension'),
        'memory_limit'    => env('DUCKDB_MEMORY_LIMIT', '256MB'),
        'temporary_limit' => '1GB',
        'threads'         => 2,
        // seconds; below the timeout of the `bulk` workers
        'timeout' => 45,
    ],

    'limits' => [
        'file_size' => ini_parse_quantity((string) env('IMPORT_EXPORT_MAX_FILE_SIZE', '25M')),
        // of an Excel file, and of the text of all its cells: one shared text may fill many
        'uncompressed_size' => ini_parse_quantity('500M'),
        'rows'              => 100_000,
        'columns'           => 100,
    ],

    'run' => [
        // a job works this long, then queues its continuation
        'seconds'    => 40,
        'page_size'  => 1_000,
        'chunk_size' => 200,
        // a run that settled nothing for this long lost its job
        'stalled_after' => 7_200,
    ],

    'retention_days' => [
        'imports' => 30,
        'exports' => 7,
    ],
];
