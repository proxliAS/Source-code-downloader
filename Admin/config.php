<?php
declare(strict_types=1);

return [
    'temp_dir' => (is_dir('/home/tmp') && is_writable('/home/tmp'))
        ? '/home/tmp/as_studio_jobs'
        : sys_get_temp_dir() . '/as_studio_jobs',
    'chunk_budget_seconds' => 25,
    'connect_timeout' => 10,
    'request_timeout' => 25,
    'max_redirects' => 5,
    'max_retries' => 3,
    'user_agent' => 'ASStudioSourceViewer/4.5 (+https://example.invalid/source-viewer; authorized website asset collector)',
    // Standard content negotiation. These headers do not bypass WAF or access controls.
    'request_headers' => [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
        'Cache-Control: no-cache',
    ],
    'allowed_schemes' => ['http', 'https'],
    'max_queue_items_per_tick' => 25,
    'zip_chunk_size' => 1048576,
    'blocked_hosts' => ['localhost', 'localhost.localdomain', 'metadata.google.internal'],
];
