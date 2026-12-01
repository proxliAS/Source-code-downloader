<?php
declare(strict_types=1);

ob_start();
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
            header('X-Content-Type-Options: nosniff');
        }
        echo api_json_encode([
            'ok' => false,
            'error' => [
                'code' => 'PHP_FATAL',
                'message' => 'A PHP fatal error interrupted the crawl request.',
                'diagnostic' => $error['message'] ?? 'Unknown fatal error',
                'file' => basename((string)($error['file'] ?? '')),
                'line' => (int)($error['line'] ?? 0),
            ],
        ], JSON_UNESCAPED_SLASHES);
    }
});

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

function api_json_encode(array $payload): string
{
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return $json !== false ? $json : '{"ok":false,"error":{"code":"JSON_ENCODE_FAILED","message":"Could not encode API response."}}';
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once dirname(__DIR__) . '/admin/crawler_lib.php';

function json_error(int $status, string $code, string $message): void
{
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($status);
    echo api_json_encode([
        'ok' => false,
        'error' => ['code' => $code, 'message' => $message],
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $cfg = require dirname(__DIR__) . '/admin/config.php';
    $rawInput = (string)file_get_contents('php://input');
    $payload = [];
    if ($rawInput !== '') {
        $decoded = json_decode($rawInput, true);
        if (!is_array($decoded)) {
            json_error(400, 'INVALID_JSON', 'Request body must be valid JSON.');
        }
        $payload = $decoded;
    }

    $action = (string)($payload['action'] ?? $_POST['action'] ?? $_GET['action'] ?? 'start');

    if ($action === 'start') {
        $url = trim((string)($payload['url'] ?? $_POST['url'] ?? $_GET['url'] ?? ''));
        if ($url === '') {
            json_error(400, 'MISSING_URL', 'Please provide a valid HTTP or HTTPS URL.');
        }
        $jobId = 'job_' . bin2hex(random_bytes(8));
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        $engine->initJob($url, [
            'same_origin_only' => $payload['same_origin_only'] ?? true,
            'template_only' => $payload['template_only'] ?? true,
        ]);
        $summary = $engine->runTick();
        $out = api_json_encode(['ok' => true, 'data' => $summary]);
        while (ob_get_level() > 0) { ob_end_clean(); }
        echo $out;
        exit;
    }

    if ($action === 'tick' || $action === 'resume') {
        $jobId = trim((string)($payload['job_id'] ?? $_POST['job_id'] ?? $_GET['job_id'] ?? ''));
        if ($jobId === '') {
            json_error(400, 'MISSING_JOB_ID', 'Missing job_id parameter.');
        }
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        $summary = $engine->runTick();
        $out = api_json_encode(['ok' => true, 'data' => $summary]);
        while (ob_get_level() > 0) { ob_end_clean(); }
        echo $out;
        exit;
    }

    if ($action === 'zip-preview') {
        $jobId = trim((string)($_GET['job_id'] ?? ''));
        if ($jobId === '') json_error(400, 'MISSING_JOB_ID', 'Missing job_id parameter.');
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        echo api_json_encode(['ok'=>true,'preview'=>$engine->zipPreview()]); exit;
    }

    if ($action === 'group') {
        $jobId = trim((string)($_GET['job_id'] ?? ''));
        $group = trim((string)($_GET['group'] ?? ''));
        if ($jobId === '' || $group === '') json_error(400, 'MISSING_SOURCE_GROUP', 'Missing job_id or group.');
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        echo api_json_encode(['ok'=>true,'content'=>$engine->readSourceGroup($group)]); exit;
    }

    if ($action === 'file') {
        $jobId = trim((string)($_GET['job_id'] ?? ''));
        $path = (string)($_GET['path'] ?? '');
        if ($jobId === '' || $path === '') {
            json_error(400, 'MISSING_FILE', 'Missing job_id or path.');
        }
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        $content = $engine->readSourceFile($path);
        $out = api_json_encode(['ok' => true, 'content' => $content]);
        while (ob_get_level() > 0) { ob_end_clean(); }
        echo $out;
        exit;
    }

    if ($action === 'logs') {
        $jobId = trim((string)($_GET['job_id'] ?? ''));
        if ($jobId === '') {
            json_error(400, 'MISSING_JOB_ID', 'Missing job_id parameter.');
        }
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        $out = api_json_encode(['ok' => true, 'logs' => $engine->readDiagnosticLog()]);
        while (ob_get_level() > 0) { ob_end_clean(); }
        echo $out;
        exit;
    }

    if ($action === 'clear-logs') {
        $jobId = trim((string)($payload['job_id'] ?? $_POST['job_id'] ?? $_GET['job_id'] ?? ''));
        if ($jobId === '') {
            json_error(400, 'MISSING_JOB_ID', 'Missing job_id parameter.');
        }
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        $engine->clearDiagnosticLog();
        $out = api_json_encode(['ok' => true, 'message' => 'Diagnostic logs cleared.']);
        while (ob_get_level() > 0) { ob_end_clean(); }
        echo $out;
        exit;
    }

    if ($action === 'status') {
        $jobId = trim((string)($payload['job_id'] ?? $_POST['job_id'] ?? $_GET['job_id'] ?? ''));
        if ($jobId === '') {
            json_error(400, 'MISSING_JOB_ID', 'Missing job_id parameter.');
        }
        $engine = new AsStudioCrawlerEngine($cfg, $jobId);
        $state = $engine->loadState();
        $out = api_json_encode(['ok' => true, 'data' => $engine->publicSummary($state)]);
        while (ob_get_level() > 0) { ob_end_clean(); }
        echo $out;
        exit;
    }

    json_error(400, 'UNKNOWN_ACTION', 'Unsupported action: ' . $action);
} catch (InvalidArgumentException $e) {
    json_error(400, 'VALIDATION_ERROR', $e->getMessage());
} catch (Throwable $e) {
    error_log('[ASStudio api/fetch.php] ' . $e->getMessage());
    json_error(500, 'INTERNAL_ERROR', 'Unable to process crawl request.');
}
