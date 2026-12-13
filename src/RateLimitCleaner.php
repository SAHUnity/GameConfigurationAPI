<?php

namespace App;

use FilesystemIterator;
use RuntimeException;
use UnexpectedValueException;

class RateLimitCleaner
{
    private string $rateLimitDir;
    private string $markerFile;

    public function __construct(?string $rateLimitDir = null)
    {
        $dir = $rateLimitDir ?? (__DIR__ . '/../var/rate_limit');
        $this->rateLimitDir = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR;
        $this->markerFile = $this->rateLimitDir . '.gc_marker';
    }

    /**
     * Clean expired (or all) .bucket rate-limit files using O(1) memory streaming.
     *
     * @return array{scanned: int, deleted: int, elapsed_ms: float}
     */
    public function clean(
        int $ttlSeconds = 120,
        int $maxFiles = 0,
        float $maxTimeMs = 0.0,
        bool $forceAll = false
    ): array {
        $startNs = hrtime(true);

        if (!is_dir($this->rateLimitDir)) {
            return [
                'scanned' => 0,
                'deleted' => 0,
                'elapsed_ms' => 0.0,
            ];
        }

        try {
            $iterator = new FilesystemIterator($this->rateLimitDir, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException) {
            return [
                'scanned' => 0,
                'deleted' => 0,
                'elapsed_ms' => round((hrtime(true) - $startNs) / 1_000_000, 2),
            ];
        }

        $now = time();
        $scanned = 0;
        $deleted = 0;

        foreach ($iterator as $fileInfo) {
            if ($maxFiles > 0 && $scanned >= $maxFiles) {
                break;
            }

            if ($maxTimeMs > 0.0 && ((hrtime(true) - $startNs) / 1_000_000) >= $maxTimeMs) {
                break;
            }

            if (!$fileInfo->isFile() || !str_ends_with($fileInfo->getFilename(), '.bucket')) {
                continue;
            }

            $scanned++;

            if (!$forceAll) {
                try {
                    $mtime = $fileInfo->getMTime();
                } catch (RuntimeException) {
                    continue;
                }

                if (($now - $mtime) <= $ttlSeconds) {
                    continue;
                }
            }

            if (@unlink($fileInfo->getPathname())) {
                $deleted++;
            }
        }

        @touch($this->markerFile);

        return [
            'scanned' => $scanned,
            'deleted' => $deleted,
            'elapsed_ms' => round((hrtime(true) - $startNs) / 1_000_000, 2),
        ];
    }

    /**
     * Check whether automatic garbage collection is due based on the marker file mtime.
     */
    public function shouldRunAutoGc(int $minIntervalSeconds = 300): bool
    {
        if (!file_exists($this->markerFile)) {
            return true;
        }

        $mtime = @filemtime($this->markerFile);
        if ($mtime === false) {
            return true;
        }

        return (time() - $mtime) >= $minIntervalSeconds;
    }

    /**
     * Stream .bucket files up to $scanCap to compute storage statistics for the Admin UI.
     *
     * @return array{
     *     total_files: int,
     *     active_files: int,
     *     expired_files: int,
     *     total_bytes: int,
     *     capped: bool,
     *     last_gc: ?int
     * }
     */
    public function getStats(int $ttlSeconds = 120, int $scanCap = 50000): array
    {
        $lastGc = null;
        if (file_exists($this->markerFile)) {
            $mtime = @filemtime($this->markerFile);
            if ($mtime !== false) {
                $lastGc = $mtime;
            }
        }

        $stats = [
            'total_files' => 0,
            'active_files' => 0,
            'expired_files' => 0,
            'total_bytes' => 0,
            'capped' => false,
            'last_gc' => $lastGc,
        ];

        if (!is_dir($this->rateLimitDir)) {
            return $stats;
        }

        try {
            $iterator = new FilesystemIterator($this->rateLimitDir, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException) {
            return $stats;
        }

        $now = time();

        foreach ($iterator as $fileInfo) {
            if ($scanCap > 0 && $stats['total_files'] >= $scanCap) {
                $stats['capped'] = true;
                break;
            }

            if (!$fileInfo->isFile() || !str_ends_with($fileInfo->getFilename(), '.bucket')) {
                continue;
            }

            try {
                $mtime = $fileInfo->getMTime();
                $size = $fileInfo->getSize();
            } catch (RuntimeException) {
                continue;
            }

            $stats['total_files']++;
            $stats['total_bytes'] += $size;

            if (($now - $mtime) <= $ttlSeconds) {
                $stats['active_files']++;
            } else {
                $stats['expired_files']++;
            }
        }

        return $stats;
    }
}
