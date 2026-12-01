<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$cfg = require dirname(__DIR__) . '/admin/config.php';
$tmpDir = (string)($cfg['temp_dir'] ?? '');
$writable = is_dir($tmpDir) ? is_writable($tmpDir) : is_writable(dirname($tmpDir));

echo json_encode([
    'ok' => true,
    'service' => 'AS Studio Source Viewer API',
    'php_version' => PHP_VERSION,
    'extensions' => [
        'curl' => extension_loaded('curl'),
        'zip' => extension_loaded('zip'),
        'zlib' => extension_loaded('zlib'),
    ],
    'limits' => [
        'memory_limit' => ini_get('memory_limit'),
        'max_execution_time' => ini_get('max_execution_time'),
        'post_max_size' => ini_get('post_max_size'),
        'upload_max_filesize' => ini_get('upload_max_filesize'),
    ],
    'temp_writable' => $writable,
    'timestamp' => gmdate('c'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
