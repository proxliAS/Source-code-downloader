<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/admin/crawler_lib.php';

function download_json_error(int $status, string $code, string $message): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode([
        'ok' => false,
        'error' => ['code' => $code, 'message' => $message],
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $cfg = require dirname(__DIR__) . '/admin/config.php';
    $jobId = trim((string)($_GET['job_id'] ?? $_POST['job_id'] ?? ''));
    if ($jobId === '') {
        download_json_error(400, 'MISSING_JOB_ID', 'A valid job_id is required.');
    }

    $engine = new AsStudioCrawlerEngine($cfg, $jobId);
    $state = $engine->loadState();
    if (isset($_GET['path'])) {
        $relative = (string)$_GET['path'];
        $file = $engine->getDownloadedAssetPath($relative);
        while (ob_get_level() > 0) { ob_end_clean(); }
        $mime = function_exists('mime_content_type') ? (mime_content_type($file) ?: 'application/octet-stream') : 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($file));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', basename($safe)) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($file);
        exit;
    }
    $zipPath = $engine->buildZipArchive();
    if (!is_file($zipPath) || !is_readable($zipPath)) {
        download_json_error(500, 'ZIP_NOT_READY', 'Generated ZIP archive is unavailable.');
    }

    $fileSize = (int)filesize($zipPath);
    if ($fileSize <= 0) {
        download_json_error(500, 'EMPTY_ZIP', 'Generated ZIP archive is empty.');
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/zip');
    $state = $engine->loadState();
    $pagePath = trim((string)(parse_url((string)($state['start_url'] ?? ''), PHP_URL_PATH) ?: ''), '/');
    $zipName = $pagePath !== '' ? basename($pagePath) : (string)(parse_url((string)($state['start_url'] ?? ''), PHP_URL_HOST) ?: 'Website');
    $zipName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $zipName) ?: 'Website';
    header('Content-Disposition: attachment; filename="' . $zipName . '-Source.zip"');
    header('Content-Length: ' . $fileSize);
    header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, must-revalidate');

    $chunkSize = max(65536, (int)($cfg['zip_chunk_size'] ?? 1048576));
    $fp = fopen($zipPath, 'rb');
    if ($fp === false) {
        download_json_error(500, 'STREAM_OPEN_FAILED', 'Could not open ZIP archive for streaming.');
    }

    $start = 0;
    $end = $fileSize - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '') {
            $start = (int)$m[1];
        }
        if ($m[2] !== '') {
            $end = min($fileSize - 1, (int)$m[2]);
        }
        if ($start > $end || $start >= $fileSize) {
            fclose($fp);
            header('Content-Range: bytes */' . $fileSize);
            download_json_error(416, 'RANGE_NOT_SATISFIABLE', 'Requested byte range is outside archive bounds.');
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
        header('Content-Length: ' . ($end - $start + 1));
    }

    fseek($fp, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($fp)) {
        $buf = fread($fp, min($chunkSize, $remaining));
        if ($buf === false || $buf === '') {
            break;
        }
        echo $buf;
        $remaining -= strlen($buf);
        if (function_exists('flush')) {
            @flush();
        }
    }
    fclose($fp);
    exit;
} catch (Throwable $e) {
    error_log('[ASStudio api/download.php] ' . $e->getMessage());
    download_json_error(500, 'DOWNLOAD_FAILED', 'Failed to prepare or stream ZIP download.');
}
