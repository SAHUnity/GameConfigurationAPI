<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require __DIR__ . '/../autoload.php';

use App\RateLimitCleaner;

$forceAll = in_array('--all', $argv ?? [], true);

$cleaner = new RateLimitCleaner();
$result = $cleaner->clean(
    ttlSeconds: 120,
    maxFiles: 0,
    maxTimeMs: 0.0,
    forceAll: $forceAll
);

$mode = $forceAll ? 'purge-all' : 'expired-only';
echo sprintf(
    "[RateLimitCleaner:%s] Scanned: %d | Deleted: %d | Elapsed: %.2f ms\n",
    $mode,
    $result['scanned'],
    $result['deleted'],
    $result['elapsed_ms']
);
