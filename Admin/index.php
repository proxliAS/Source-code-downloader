<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
$cfg = require __DIR__ . '/config.php';
echo json_encode(['ok' => true, 'module' => 'AS Studio Admin', 'temp_dir' => $cfg['temp_dir']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
