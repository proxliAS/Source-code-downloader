<?php
declare(strict_types=1);

final class AsStudioCrawlerEngine
{
    private array $config;
    private string $jobDir;

    public function __construct(array $config, string $jobId)
    {
        $this->config = $config;
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
        if ($safeId === '' || $safeId === null) {
            throw new InvalidArgumentException('Invalid job ID.');
        }

        $baseTemp = rtrim((string)$config['temp_dir'], '/');
        if (!is_dir($baseTemp) && !@mkdir($baseTemp, 0750, true) && !is_dir($baseTemp)) {
            throw new RuntimeException('Temporary storage directory is not writable.');
        }

        $this->jobDir = $baseTemp . '/' . $safeId;
        foreach (['', '/files', '/chunks'] as $sub) {
            $p = $this->jobDir . $sub;
            if (!is_dir($p) && !@mkdir($p, 0750, true) && !is_dir($p)) {
                throw new RuntimeException('Failed creating job subdirectory.');
            }
        }
    }

    public function initJob(string $startUrl, array $options = []): array
    {
        $normalizedStart = $this->normalizeUrl($startUrl, null);
        if ($normalizedStart === null) {
            throw new InvalidArgumentException('Invalid or disallowed start URL.');
        }
        $this->assertSafeUrl($normalizedStart);

        $parsed = parse_url($normalizedStart);
        $originHost = strtolower((string)($parsed['host'] ?? ''));
        $originScheme = strtolower((string)($parsed['scheme'] ?? 'https'));
        $originPort = isset($parsed['port']) ? (int)$parsed['port'] : ($originScheme === 'https' ? 443 : 80);

        $state = [
            'job_id' => basename($this->jobDir),
            'start_url' => $normalizedStart,
            'origin_scheme' => $originScheme,
            'origin_host' => $originHost,
            'origin_port' => $originPort,
            'same_origin_only' => isset($options['same_origin_only']) ? (bool)$options['same_origin_only'] : true,
            // Template-only mode collects the submitted page and its static dependencies, not navigation pages.
            'template_only' => isset($options['template_only']) ? (bool)$options['template_only'] : true,
            'status' => 'queued',
            'created_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'queue' => [[
                'url' => $normalizedStart,
                'referer' => null,
                'depth' => 0,
                'type' => 'html',
                'attempts' => 0,
            ]],
            'visited' => [],
            'manifest' => [],
            'stats' => [
                'discovered' => 1,
                'downloaded' => 0,
                'failed' => 0,
                'skipped' => 0,
                'total_bytes' => 0,
                'ticks' => 0,
            ],
        ];

        $this->saveState($state);
        return $this->publicSummary($state);
    }

    public function loadState(): array
    {
        $path = $this->jobDir . '/state.json';
        if (!is_file($path)) {
            throw new RuntimeException('Crawl job not found.');
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            throw new RuntimeException('Crawl state file is empty or unreadable.');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Crawl state JSON is malformed.');
        }
        return $decoded;
    }

    public function saveState(array $state): void
    {
        $state['updated_at'] = gmdate('c');
        $path = $this->jobDir . '/state.json';
        $tmp = $path . '.tmp.' . getmypid();
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Failed persisting crawl state.');
        }
    }

    public function runTick(): array
    {
        $state = $this->loadState();
        if (in_array($state['status'], ['completed', 'failed'], true)) {
            return $this->publicSummary($state);
        }
        $cooldownUntil = (int)($state['rate_limited_until'] ?? 0);
        if ($cooldownUntil > time()) {
            $state['status'] = 'rate_limited';
            return $this->publicSummary($state);
        }
        unset($state['rate_limited_until']);
        $state['status'] = 'running';
        $state['stats']['ticks'] = ((int)($state['stats']['ticks'] ?? 0)) + 1;
        $startTime = microtime(true);
        $budget = max(5.0, min(40.0, (float)($this->config['chunk_budget_seconds'] ?? 25)));
        $maxItems = max(1, (int)($this->config['max_queue_items_per_tick'] ?? 25));
        $processed = 0;

        while (!empty($state['queue']) && $processed < $maxItems) {
            if ((microtime(true) - $startTime) >= $budget || (microtime(true) - $startTime) >= 50.0) {
                $state['status'] = 'paused';
                $this->saveState($state);
                return $this->publicSummary($state);
            }

            $item = array_shift($state['queue']);
            if (!is_array($item) || empty($item['url'])) {
                continue;
            }

            $url = (string)$item['url'];
            $attempts = (int)($item['attempts'] ?? 0);
            $maxRetries = (int)($this->config['max_retries'] ?? 3);
            $urlHash = sha1($url);

            if (isset($state['visited'][$urlHash]) && $state['visited'][$urlHash] === 'done') {
                continue;
            }

            $processed++;

            try {
                $this->assertSafeUrl($url);
                // Pace requests so shared-host/CDN rate limits are less likely to trigger.
                $requestGapMs = max(0, min(5000, (int)($this->config['request_gap_ms'] ?? 900)));
                if ($requestGapMs > 0) { usleep($requestGapMs * 1000); }
                $fetch = $this->downloadUrl($url, $item['referer'] ?? null);

                if (!$fetch['ok']) {
                    $this->writeDiagnostic('error', 'Fetch failed', ['url' => $url, 'attempt' => $attempts + 1, 'http_code' => $fetch['http_code'] ?? 0, 'reason' => $fetch['error'] ?? 'Unknown fetch error', 'failure_class' => $fetch['failure_class'] ?? 'unknown', 'content_type' => $fetch['content_type'] ?? '', 'response_sample' => $fetch['response_sample'] ?? '']);
                    if ((int)($fetch['http_code'] ?? 0) === 429) {
                        // Stop the entire origin crawl on rate limiting; do not amplify with per-file retries.
                        $item['attempts'] = $attempts + 1;
                        array_unshift($state['queue'], $item);
                        $state['status'] = 'rate_limited';
                        $state['rate_limited_until'] = time() + 60;
                        $this->writeDiagnostic('warning', 'Crawl paused after HTTP 429', ['url'=>$url, 'resume_after'=>gmdate('c', $state['rate_limited_until']), 'cooldown_seconds'=>60]);
                        $this->saveState($state);
                        return $this->publicSummary($state);
                    }
                    if ($attempts + 1 < $maxRetries && $fetch['retryable']) {
                        $item['attempts'] = $attempts + 1;
                        $state['queue'][] = $item;
                        $this->saveState($state);
                        continue;
                    }
                    $relPath = $this->urlToArchivePath($url, $state['origin_host']);
                    $state['visited'][$urlHash] = 'failed';
                    $state['stats']['failed']++;
                    $state['manifest'][$urlHash] = [
                        'url' => $url,
                        'archive_path' => $relPath,
                        'status' => 'failed',
                        'http_code' => $fetch['http_code'],
                        'reason' => $fetch['error'] ?? 'Download failed',
                        'bytes' => 0,
                        'sha256' => null,
                    ];
                    $this->saveState($state);
                    continue;
                }

                $tmpBody = $fetch['tmp_path'];
                $actualSize = is_file($tmpBody) ? (int)filesize($tmpBody) : 0;
                $sha256 = is_file($tmpBody) ? (string)hash_file('sha256', $tmpBody) : '';

                // libcurl validates transport completeness (CURLE_PARTIAL_FILE);
                // do not compare decoded bytes against a wire Content-Length header.

                $finalUrl = $fetch['effective_url'] ?: $url;
                $contentType = strtolower((string)($fetch['content_type'] ?? ''));
                $relPath = ($urlHash === sha1((string)$state['start_url'])) ? 'index.html' : $this->urlToArchivePath($finalUrl, $state['origin_host']);
                $destFile = $this->jobDir . '/files/' . $relPath;
                $destDir = dirname($destFile);

                if (!is_dir($destDir) && !@mkdir($destDir, 0750, true) && !is_dir($destDir)) {
                    @unlink($tmpBody);
                    throw new RuntimeException('Failed creating asset directory.');
                }

                if (!@rename($tmpBody, $destFile)) {
                    @copy($tmpBody, $destFile);
                    @unlink($tmpBody);
                }

                if (!is_file($destFile) || filesize($destFile) !== $actualSize) {
                    throw new RuntimeException('Saved file size verification failed.');
                }

                $state['visited'][$urlHash] = 'done';
                $state['stats']['downloaded']++;
                $state['stats']['total_bytes'] += $actualSize;
                $state['manifest'][$urlHash] = [
                    'url' => $finalUrl,
                    'requested_url' => $url,
                    'archive_path' => $relPath,
                    'status' => 'downloaded',
                    'http_code' => $fetch['http_code'],
                    'content_type' => $contentType,
                    'bytes' => $actualSize,
                    'sha256' => $sha256,
                    'reason' => null,
                ];

                $ext = strtolower(pathinfo(parse_url($finalUrl, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
                $discovered = [];
                if ($actualSize > 0 && $actualSize <= 25 * 1024 * 1024) {
                    $content = (string)@file_get_contents($destFile);
                    if (str_contains($contentType, 'html') || in_array($ext, ['html', 'htm', 'php'], true)) {
                        $discovered = array_merge($discovered, $this->extractHtmlLinks($content, $finalUrl));
                    }
                    if (str_contains($contentType, 'css') || $ext === 'css') {
                        $discovered = array_merge($discovered, $this->extractCssLinks($content, $finalUrl));
                    }
                    if (str_contains($contentType, 'javascript') || in_array($ext, ['js', 'mjs', 'cjs'], true)) {
                        $discovered = array_merge($discovered, $this->extractJsLinks($content, $finalUrl));
                    }
                    if (str_contains($contentType, 'mpegurl') || $ext === 'm3u8' || str_contains($contentType, 'dash+xml') || $ext === 'mpd' || str_contains($contentType, 'xml') || $ext === 'xml') {
                        $discovered = array_merge($discovered, $this->extractManifestLinks($content, $finalUrl));
                    }
                }

                foreach ($discovered as $rawLink) {
                    $norm = $this->normalizeUrl($rawLink, $finalUrl);
                    if ($norm === null) {
                        continue;
                    }
                    // Bundlers often store root asset references as "assets/name.js" inside /assets/*.js chunks.
                    // Treat that pattern as site-root-relative instead of producing /assets/assets/name.js.
                    $rawTrim = trim((string)$rawLink);
                    $basePath = (string)(parse_url($finalUrl, PHP_URL_PATH) ?? '');
                    if (preg_match('~^assets/[^/]+$~i', $rawTrim) && str_starts_with($basePath, '/assets/')) {
                        $parts = parse_url($norm);
                        if (is_array($parts)) {
                            $norm = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . '/'. $rawTrim;
                        }
                    }
                    // Template-only mode never follows HTML/navigation routes; it only queues explicit asset dependencies.
                    if (!empty($state['template_only']) && !$this->isLikelyAssetUrl($norm)) {
                        continue;
                    }
                    // Keep page navigation on the source origin, but allow public CDN/media dependencies.
                    if ($state['same_origin_only'] && !$this->isSameOrigin($norm, $state) && !$this->isLikelyAssetUrl($norm)) {
                        continue;
                    }
                    $discHash = sha1($norm);
                    if (!isset($state['visited'][$discHash]) && !$this->isInQueue($state['queue'], $norm)) {
                        $state['queue'][] = [
                            'url' => $norm,
                            'referer' => $finalUrl,
                            'depth' => ((int)($item['depth'] ?? 0)) + 1,
                            'type' => 'auto',
                            'attempts' => 0,
                        ];
                        $state['stats']['discovered']++;
                    }
                }

                $this->saveState($state);
            } catch (Throwable $e) {
                $relPath = $this->urlToArchivePath($url, $state['origin_host']);
                $state['visited'][$urlHash] = 'blocked_or_error';
                $state['stats']['failed']++;
                $state['manifest'][$urlHash] = [
                    'url' => $url,
                    'archive_path' => $relPath,
                    'status' => 'blocked_or_error',
                    'http_code' => 0,
                    'reason' => $e->getMessage(),
                    'bytes' => 0,
                    'sha256' => null,
                ];
                $this->writeDiagnostic('error', 'Crawler exception', ['url' => $url, 'reason' => $e->getMessage(), 'file' => basename($e->getFile()), 'line' => $e->getLine()]);
                error_log('[ASStudioCrawlerEngine] ' . $url . ' -> ' . $e->getMessage());
                $this->saveState($state);
            }
        }

        $state['status'] = empty($state['queue']) ? 'completed' : 'paused';
        $this->saveState($state);
        return $this->publicSummary($state);
    }

    public function buildZipArchive(): string
    {
        $state = $this->loadState();
        $zipPath = $this->jobDir . '/export.zip';
        $tmpZip = $zipPath . '.tmp.' . getmypid();

        $zip = new ZipArchive();
        $openRes = $zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($openRes !== true) {
            throw new RuntimeException('Failed opening ZIP archive for writing (code ' . $openRes . ').');
        }

        $manifestEntries = [];
        $startUrl = (string)($state['start_url'] ?? '');
        $pagePath = trim((string)(parse_url($startUrl, PHP_URL_PATH) ?: ''), '/');
        $folderSeed = $pagePath !== '' ? basename($pagePath) : (string)(parse_url($startUrl, PHP_URL_HOST) ?: 'website');
        $folderName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $folderSeed) ?: 'Website';
        $folderName = trim($folderName, '.-_');
        if ($folderName === '') $folderName = 'Website';
        $zipRoot = $folderName . '/';
        $forbidden = ['index.php', 'api/', 'admin/', 'terms.php', 'privacy.php', '.htaccess'];

        foreach ($state['manifest'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $relPath = $this->sanitizeArchivePath((string)($entry['archive_path'] ?? ''));
            $status = (string)($entry['status'] ?? 'unknown');
            $srcFile = $this->jobDir . '/files/' . $relPath;

            $isForbidden = false;
            foreach ($forbidden as $fb) {
                if ($relPath === rtrim($fb, '/') || str_starts_with($relPath, $fb)) {
                    $isForbidden = true;
                    break;
                }
            }
            if ($isForbidden) {
                $manifestEntries[] = $entry + ['zip_included' => false, 'zip_reason' => 'Excluded Source Viewer path'];
                continue;
            }

            if ($status === 'downloaded' && is_file($srcFile) && is_readable($srcFile)) {
                $actualSize = (int)filesize($srcFile);
                $actualSha = (string)hash_file('sha256', $srcFile);
                $expectedSize = (int)($entry['bytes'] ?? $actualSize);
                $expectedSha = (string)($entry['sha256'] ?? $actualSha);

                $zipAdded = false;
                if ($actualSize === $expectedSize && hash_equals($expectedSha, $actualSha)) {
                    if ($relPath === 'index.html') {
                        $html = (string)file_get_contents($srcFile);
                        $startPath = (string)(parse_url((string)($state['start_url'] ?? ''), PHP_URL_PATH) ?: '/');
                        if ($startPath === '/') {
                            $startPath = '';
                        }
                        $routeBootstrap = '<script>(function(){var p=' . json_encode($startPath, JSON_UNESCAPED_SLASHES) . ';if(p&&p!=="/"&&location.pathname==="/"){try{history.replaceState(null,"",p+location.search+location.hash);}catch(e){}}})();</script>';
                        if (stripos($html, '</head>') !== false) {
                            $html = preg_replace('~</head>~i', $routeBootstrap . '</head>', $html, 1);
                        } else {
                            $html = $routeBootstrap . $html;
                        }
                        $zipAdded = $zip->addFromString($zipRoot . $relPath, $html);
                    } else {
                        $zipAdded = $zip->addFile($srcFile, $zipRoot . $relPath);
                    }
                }
                if ($zipAdded) {
                    $manifestEntries[] = [
                        'url' => $entry['url'] ?? '',
                        'archive_path' => $relPath,
                        'status' => 'downloaded',
                        'zip_included' => true,
                        'bytes' => $actualSize,
                        'sha256' => $actualSha,
                        'reason' => null,
                    ];
                    continue;
                }
            }

            $manifestEntries[] = [
                'url' => $entry['url'] ?? '',
                'archive_path' => $relPath,
                'status' => $status,
                'zip_included' => false,
                'bytes' => (int)($entry['bytes'] ?? 0),
                'sha256' => $entry['sha256'] ?? null,
                'reason' => $entry['reason'] ?? 'Unavailable or checksum mismatch',
            ];
        }

        $manifestJson = json_encode([
            'generator' => 'AS Studio Source Viewer',
            'generated_at' => gmdate('c'),
            'start_url' => $state['start_url'] ?? '',
            'crawl_status' => $state['status'] ?? '',
            'remaining_queue' => count($state['queue'] ?? []),
            'stats' => $state['stats'] ?? [],
            'files' => $manifestEntries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $zip->addFromString($zipRoot . 'as-studio-manifest.json', (string)$manifestJson);

        if (!$zip->close()) {
            @unlink($tmpZip);
            throw new RuntimeException('Failed finalizing ZIP archive.');
        }

        if (!@rename($tmpZip, $zipPath)) {
            @unlink($tmpZip);
            throw new RuntimeException('Failed moving finalized ZIP archive into place.');
        }

        return $zipPath;
    }

    public function zipPreview(): array
    {
        $state = $this->loadState();
        $files = [];
        $counts = ['html'=>0,'css'=>0,'js'=>0,'images'=>0,'video'=>0,'audio'=>0,'fonts'=>0,'other'=>0];
        $total = 0;
        foreach (($state['manifest'] ?? []) as $entry) {
            if (!is_array($entry) || ($entry['status'] ?? '') !== 'downloaded') continue;
            $path = (string)($entry['archive_path'] ?? '');
            if ($path === '') continue;
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $group = match ($ext) {
                'html','htm' => 'html', 'css' => 'css', 'js','mjs','cjs' => 'js',
                'png','jpg','jpeg','gif','webp','avif','svg','ico' => 'images',
                'mp4','webm','mov','m4v','mkv','m3u8','mpd','ts','m4s' => 'video',
                'mp3','wav','aac','ogg','oga','flac','m4a' => 'audio',
                'woff','woff2','ttf','otf','eot' => 'fonts', default => 'other'
            };
            $counts[$group]++;
            $bytes = (int)($entry['bytes'] ?? 0); $total += $bytes;
            $files[] = ['path'=>$path,'type'=>$group,'bytes'=>$bytes];
        }
        usort($files, static fn($a,$b) => strcmp($a['path'],$b['path']));
        return ['files'=>$files,'counts'=>$counts,'total_bytes'=>$total,'file_count'=>count($files),'status'=>$state['status'] ?? 'unknown'];
    }

    public function getDownloadedAssetPath(string $relativePath): string
    {
        $safe = $this->sanitizeArchivePath($relativePath);
        if ($safe !== $relativePath || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) {
            throw new InvalidArgumentException('Invalid asset path.');
        }
        $state = $this->loadState();
        foreach (($state['manifest'] ?? []) as $entry) {
            if (($entry['archive_path'] ?? '') === $safe && ($entry['status'] ?? '') === 'downloaded') {
                $file = $this->jobDir . '/files/' . $safe;
                if (is_file($file) && is_readable($file)) return $file;
            }
        }
        throw new InvalidArgumentException('Downloaded asset is not available.');
    }

    public function readSourceGroup(string $group): string
    {
        $allowed = [
            'html'=>['html','htm'],
            'css'=>['css'],
            'js'=>['js','mjs','cjs'],
            'php'=>['php','phtml'],
            'json'=>['json','webmanifest'],
            'xml'=>['xml'],
            'txt'=>['txt'],
            'md'=>['md','markdown'],
            'svg'=>['svg'],
            'sql'=>['sql'],
            'other'=>['yaml','yml','ini','conf','csv','map']
        ];
        if (!isset($allowed[$group])) throw new InvalidArgumentException('Unsupported source group.');
        $state = $this->loadState(); $parts = [];
        foreach (($state['manifest'] ?? []) as $entry) {
            if (($entry['status'] ?? '') !== 'downloaded') continue;
            $path = (string)($entry['archive_path'] ?? '');
            if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $allowed[$group], true)) continue;
            $file = $this->jobDir . '/files/' . $this->sanitizeArchivePath($path);
            if (!is_file($file) || !is_readable($file)) continue;
            $parts[] = "/* ===== " . $path . " ===== */\n" . (string)file_get_contents($file);
        }
        if (!$parts) throw new RuntimeException('No downloaded ' . strtoupper($group) . ' files found.');
        $result = implode("\n\n", $parts);
        return $result;
    }

    public function readSourceFile(string $relativePath): string
    {
        $safe = $this->sanitizeArchivePath($relativePath);
        if ($safe !== $relativePath || str_contains($relativePath, '..') || str_starts_with($relativePath, '/')) {
            throw new InvalidArgumentException('Invalid source file path.');
        }
        $allowed = ['html','htm','css','js','mjs','cjs','json','xml','txt','md','svg','webmanifest','map','php'];
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) {
            throw new InvalidArgumentException('Copy Code is available only for text-based source files.');
        }
        $state = $this->loadState();
        $found = false;
        foreach (($state['manifest'] ?? []) as $entry) {
            if (($entry['archive_path'] ?? '') === $safe && ($entry['status'] ?? '') === 'downloaded') {
                $found = true;
                break;
            }
        }
        if (!$found) {
            throw new InvalidArgumentException('Source file is not present in the downloaded manifest.');
        }
        $file = $this->jobDir . '/files/' . $safe;
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Source file is unavailable.');
        }
        $size = (int)filesize($file);
        if ($size > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('This source file is larger than the 2 MB copy limit.');
        }
        $content = file_get_contents($file);
        if ($content === false || preg_match('//u', $content) !== 1) {
            throw new InvalidArgumentException('This file is not valid UTF-8 text.');
        }
        return $content;
    }

    private function writeDiagnostic(string $level, string $message, array $context = []): void
    {
        $record = [
            'time' => gmdate('c'),
            'level' => strtoupper($level),
            'message' => $message,
            'context' => $context,
        ];
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        @file_put_contents($this->jobDir . '/error.log', $line, FILE_APPEND | LOCK_EX);
    }

    public function readDiagnosticLog(): string
    {
        $file = $this->jobDir . '/error.log';
        if (!is_file($file)) return "No diagnostic errors recorded for this crawl job.";
        $content = (string)@file_get_contents($file);
        // Keep browser/API responses bounded while retaining the latest useful records.
        return strlen($content) > 500000 ? substr($content, -500000) : $content;
    }

    public function clearDiagnosticLog(): void
    {
        $file = $this->jobDir . '/error.log';
        if (is_file($file) && !@file_put_contents($file, '', LOCK_EX)) {
            throw new RuntimeException('Could not clear diagnostic log. Check hosting write permissions.');
        }
    }

    public function publicSummary(array $state): array
    {
        return [
            'job_id' => $state['job_id'],
            'start_url' => $state['start_url'],
            'status' => $state['status'],
            'resume_after' => isset($state['rate_limited_until']) ? gmdate('c', (int)$state['rate_limited_until']) : null,
            'retry_after_seconds' => max(0, (int)($state['rate_limited_until'] ?? 0) - time()),
            'remaining_queue' => count($state['queue'] ?? []),
            'stats' => $state['stats'] ?? [],
            'manifest' => array_values($state['manifest'] ?? []),
            'updated_at' => $state['updated_at'] ?? gmdate('c'),
        ];
    }

    private function downloadUrl(string $url, ?string $referer): array
    {
        $tmpFile = $this->jobDir . '/chunks/' . bin2hex(random_bytes(10)) . '.bin';
        $fp = @fopen($tmpFile, 'wb');
        if ($fp === false) {
            return ['ok' => false, 'retryable' => false, 'error' => 'Cannot open temporary chunk file.', 'http_code' => 0];
        }

        $expectedLength = null;
        $contentType = '';
        $contentEncoding = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => (int)($this->config['max_redirects'] ?? 5),
            CURLOPT_CONNECTTIMEOUT => (int)($this->config['connect_timeout'] ?? 10),
            CURLOPT_TIMEOUT => (int)($this->config['request_timeout'] ?? 25),
            CURLOPT_USERAGENT => (string)($this->config['user_agent'] ?? 'ASStudioSourceViewer/4.5'),
            CURLOPT_HTTPHEADER => array_values(array_filter((array)($this->config['request_headers'] ?? []), 'is_string')),
            CURLOPT_ENCODING => '',
            CURLOPT_FAILONERROR => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$expectedLength, &$contentType, &$contentEncoding) {
                $len = strlen($headerLine);

                // A new status line means a redirect/interim response; discard its headers.
                if (preg_match('/^HTTP\\//i', $headerLine)) {
                    $expectedLength = null;
                    $contentType = '';
                    $contentEncoding = '';
                    return $len;
                }

                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $k = strtolower(trim($parts[0]));
                    $v = trim($parts[1]);
                    if ($k === 'content-length' && ctype_digit($v)) {
                        $expectedLength = (int)$v;
                    } elseif ($k === 'content-type') {
                        $contentType = $v;
                    } elseif ($k === 'content-encoding') {
                        $contentEncoding = strtolower($v);
                        // CURLOPT_ENCODING decompresses the body, so wire Content-Length
                        // is not comparable to the number of bytes written to CURLOPT_FILE.
                        if ($contentEncoding !== '' && $contentEncoding !== 'identity') {
                            $expectedLength = null;
                        }
                    }
                }
                return $len;
            },
        ]);

        if ($referer !== null && $referer !== '') {
            curl_setopt($ch, CURLOPT_REFERER, $referer);
        }

        $ok = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $curlErr = curl_error($ch);
        $curlErrno = curl_errno($ch);
        $responseContentType = $contentType;
        curl_close($ch);
        fclose($fp);

        if ($effectiveUrl !== '') {
            try {
                $this->assertSafeUrl($effectiveUrl);
            } catch (Throwable $e) {
                @unlink($tmpFile);
                return ['ok' => false, 'retryable' => false, 'error' => 'Redirect blocked: ' . $e->getMessage(), 'http_code' => $httpCode];
            }
        }

        if ($ok === false || $httpCode >= 400 || $httpCode === 0) {
            $bodySample = '';
            if (is_file($tmpFile)) {
                $sample = @file_get_contents($tmpFile, false, null, 0, 1200);
                if (is_string($sample)) {
                    $bodySample = trim(preg_replace('/\\s+/', ' ', strip_tags($sample)));
                }
            }
            @unlink($tmpFile);
            return [
                'ok' => false,
                'retryable' => ($curlErrno !== 0) || ($httpCode >= 500) || ($httpCode === 429),
                'error' => $curlErr !== '' ? $curlErr : ('HTTP ' . $httpCode),
                'http_code' => $httpCode,
                'content_type' => $responseContentType,
                'response_sample' => substr($bodySample, 0, 500),
                'failure_class' => $httpCode === 403 ? 'access_denied_or_waf' : ($httpCode === 429 ? 'rate_limited' : ($httpCode >= 500 ? 'remote_server_error' : 'http_error')),
            ];
        }

        return [
            'ok' => true,
            'tmp_path' => $tmpFile,
            'http_code' => $httpCode,
            'effective_url' => $effectiveUrl !== '' ? $effectiveUrl : $url,
            'content_type' => $contentType,
            'expected_length' => $expectedLength,
        ];
    }

    private function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new RuntimeException('Malformed URL.');
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Unsupported protocol scheme.');
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '' || in_array($host, $this->config['blocked_hosts'] ?? [], true)) {
            throw new RuntimeException('Disallowed target host.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicIp($host);
            return;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records) && !empty($records)) {
            foreach ($records as $rec) {
                $ip = $rec['ip'] ?? ($rec['ipv6'] ?? null);
                if (is_string($ip) && $ip !== '') {
                    $this->assertPublicIp($ip);
                }
            }
        } else {
            $ipv4 = @gethostbyname($host);
            if ($ipv4 !== $host && filter_var($ipv4, FILTER_VALIDATE_IP)) {
                $this->assertPublicIp($ipv4);
            }
        }
    }

    private function assertPublicIp(string $ip): void
    {
        $valid = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($valid === false) {
            throw new RuntimeException('Private or reserved IP address blocked.');
        }
    }

    private function normalizeUrl(string $rawUrl, ?string $baseUrl): ?string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            return null;
        }
        foreach (['javascript:', 'mailto:', 'tel:', 'data:', 'blob:', 'sms:', 'about:'] as $prefix) {
            if (stripos($trimmed, $prefix) === 0) {
                return null;
            }
        }

        $resolved = $trimmed;
        if (!preg_match('#^https?://#i', $trimmed)) {
            if ($baseUrl === null || $baseUrl === '') {
                return null;
            }
            $resolved = $this->resolveRelativeUrl($baseUrl, $trimmed);
        }

        $hashPos = strpos($resolved, '#');
        if ($hashPos !== false) {
            $resolved = substr($resolved, 0, $hashPos);
        }

        $parts = parse_url($resolved);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? (int)$parts['port'] : null;
        $portStr = '';
        if ($port !== null && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            $portStr = ':' . $port;
        }
        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }
        $query = isset($parts['query']) && $parts['query'] !== '' ? ('?' . $parts['query']) : '';
        return $scheme . '://' . $host . $portStr . $path . $query;
    }

    private function resolveRelativeUrl(string $base, string $rel): string
    {
        $b = parse_url($base);
        $scheme = $b['scheme'] ?? 'http';
        $host = $b['host'] ?? '';
        $port = isset($b['port']) ? ':' . $b['port'] : '';
        $basePath = $b['path'] ?? '/';

        if (str_starts_with($rel, '//')) {
            return $scheme . ':' . $rel;
        }
        $path = str_starts_with($rel, '/')
            ? $rel
            : ((preg_replace('#/[^/]*$#', '/', $basePath) ?: '/') . $rel);

        $segments = explode('/', $path);
        $stack = [];
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($stack);
            } else {
                $stack[] = $seg;
            }
        }
        $finalPath = '/' . implode('/', $stack);
        if (str_ends_with($path, '/') && $finalPath !== '/') {
            $finalPath .= '/';
        }
        return $scheme . '://' . $host . $port . $finalPath;
    }

    private function isSameOrigin(string $url, array $state): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) {
            return false;
        }
        $scheme = strtolower($p['scheme'] ?? 'http');
        $host = strtolower($p['host']);
        $port = isset($p['port']) ? (int)$p['port'] : ($scheme === 'https' ? 443 : 80);
        return $host === (string)$state['origin_host'] && $port === (int)$state['origin_port'];
    }

    private function isInQueue(array $queue, string $url): bool
    {
        foreach ($queue as $item) {
            if (is_array($item) && (($item['url'] ?? '') === $url)) {
                return true;
            }
        }
        return false;
    }

    public function urlToArchivePath(string $url, string $originHost = ''): string
    {
        $parts = parse_url($url);
        $path = (string)($parts['path'] ?? '/index.html');
        if ($path === '' || str_ends_with($path, '/')) {
            $path .= 'index.html';
        }
        $path = ltrim($path, '/');

        if (!empty($parts['query'])) {
            $qSafe = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$parts['query']);
            $qHash = substr(sha1((string)$parts['query']), 0, 8);
            $ext = pathinfo($path, PATHINFO_EXTENSION);
            if ($ext !== '') {
                $base = substr($path, 0, -(strlen($ext) + 1));
                $path = $base . '__' . substr((string)$qSafe, 0, 24) . '_' . $qHash . '.' . $ext;
            } else {
                $path .= '__' . $qHash;
            }
        }

        $host = strtolower((string)($parts['host'] ?? ''));
        if ($originHost !== '' && $host !== '' && $host !== strtolower($originHost)) {
            $path = '_external/' . $host . '/' . $path;
        }

        return $this->sanitizeArchivePath($path);
    }

    public function sanitizeArchivePath(string $path): string
    {
        $parts = explode('/', str_replace('\\', '/', $path));
        $safe = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                continue;
            }
            $s = preg_replace('/[^a-zA-Z0-9._-]/', '_', $part);
            if ($s !== '' && $s !== null) {
                $safe[] = $s;
            }
        }
        return !empty($safe) ? implode('/', $safe) : 'index.html';
    }


    private function isLikelyAssetUrl(string $url): bool
    {
        $path = strtolower((string)(parse_url($url, PHP_URL_PATH) ?? ''));
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($ext, [
            'css','js','mjs','cjs','json','xml','webmanifest','map',
            'png','jpg','jpeg','gif','webp','avif','svg','ico',
            'mp4','webm','mov','m4v','mkv','mp3','wav','aac','ogg','oga','flac','m4a',
            'woff','woff2','ttf','otf','eot',
            'pdf','zip','m3u8','mpd','ts','m4s'
        ], true);
    }

    private function extractHtmlLinks(string $html, string $baseUrl): array
    {
        $found = [];
        if ($html === '') {
            return $found;
        }
        if (preg_match_all("~\\b(?:href|src|data-src|data-lazy-src|data-background|data-bg|poster|data-poster)\\s*=\\s*(?:\"([^\"]*)\"|'([^']*)'|([^\\s>]+))~i", $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $raw = $m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : ($m[3] ?? ''));
                $val = html_entity_decode((string)$raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($val !== '') {
                    $found[] = $val;
                }
            }
        }
        if (preg_match_all("~\\b(?:srcset|data-srcset)\\s*=\\s*(?:\"([^\"]*)\"|'([^']*)')~i", $html, $srcsets, PREG_SET_ORDER)) {
            foreach ($srcsets as $s) {
                $rawSet = $s[1] !== '' ? $s[1] : ($s[2] ?? '');
                $decodedSet = html_entity_decode((string)$rawSet, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                foreach (explode(',', $decodedSet) as $candidate) {
                    $tokens = preg_split('/\s+/', trim($candidate));
                    if (!empty($tokens[0])) {
                        $found[] = $tokens[0];
                    }
                }
            }
        }
        if (preg_match_all("~<style\\b[^>]*>(.*?)</style>~is", $html, $styles)) {
            foreach ($styles[1] as $cssBlock) {
                $found = array_merge($found, $this->extractCssLinks((string)$cssBlock, $baseUrl));
            }
        }
        return $found;
    }

    private function extractCssLinks(string $css, string $baseUrl): array
    {
        $found = [];
        if ($css === '') {
            return $found;
        }
        if (preg_match_all("~@import\\s+(?:url\\(\\s*)?(?:\"([^\"]+)\"|'([^']+)'|([^\\s;)]+))\\s*\\)?~i", $css, $imports, PREG_SET_ORDER)) {
            foreach ($imports as $imp) {
                $u = $imp[1] !== '' ? $imp[1] : ($imp[2] !== '' ? $imp[2] : ($imp[3] ?? ''));
                if ($u !== '') {
                    $found[] = trim((string)$u);
                }
            }
        }
        if (preg_match_all("~url\\(\\s*(?:\"([^\"]*)\"|'([^']*)'|([^ )\\s]+))\\s*\\)~i", $css, $urls, PREG_SET_ORDER)) {
            foreach ($urls as $uMatch) {
                $u = $uMatch[1] !== '' ? $uMatch[1] : ($uMatch[2] !== '' ? $uMatch[2] : ($uMatch[3] ?? ''));
                if ($u !== '') {
                    $found[] = trim((string)$u);
                }
            }
        }
        return $found;
    }

    private function extractJsLinks(string $js, string $baseUrl): array
    {
        $found = [];
        if ($js === '') {
            return $found;
        }
        if (preg_match_all("~(?:import\\s+(?:[^\"']+from\\s+)?|import\\s*\\(\\s*|fetch\\s*\\(\\s*)(?:\"([^\"]+)\"|'([^']+)')~i", $js, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $u = $m[1] !== '' ? $m[1] : ($m[2] ?? '');
                if ($u !== '') {
                    $found[] = (string)$u;
                }
            }
        }
        if (preg_match_all("~[\"']((?:\\.?\\.?/)?[a-zA-Z0-9_./-]+\\.(?:js|mjs|css|json|xml|webmanifest|map|png|jpe?g|gif|webp|avif|svg|mp4|webm|mov|m4v|mp3|wav|aac|ogg|flac|woff2?|ttf|otf|pdf|zip|m3u8|mpd|ts|m4s))(?:\\?[^\"']*)?[\"']~i", $js, $assets)) {
            foreach ($assets[1] as $u) {
                $found[] = (string)$u;
            }
        }
        return $found;
    }

    private function extractManifestLinks(string $text, string $baseUrl): array
    {
        $found = [];
        if ($text === '') {
            return $found;
        }
        foreach (preg_split('/\R+/', $text) as $line) {
            $t = trim((string)$line);
            if ($t !== '' && !str_starts_with($t, '#')) {
                $found[] = $t;
            }
        }
        if (preg_match_all("~\\b(?:media|initialization|sourceURL)=[\"']([^\"']+)[\"']~i", $text, $mpd)) {
            foreach ($mpd[1] as $u) {
                $found[] = (string)$u;
            }
        }
        return $found;
    }
}
