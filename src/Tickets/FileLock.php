<?php

namespace Ceneka\Arca\Tickets;

use RuntimeException;

/**
 * A lock backed by flock(2) on one file per key.
 *
 * It works across processes on the same machine (PHP-FPM workers, queue
 * workers, cron). On a multi-host deployment use a shared lock instead (a
 * database advisory lock, Redis, etc.). It blocks until the lock is free and
 * is not reentrant: the same process must not nest a key.
 */
final class FileLock implements Lock
{
    public function __construct(private readonly string $directory) {}

    public function synchronized(string $key, callable $callback): mixed
    {
        $this->ensureDirectory();

        $file = rtrim($this->directory, '/').'/'.hash('sha256', $key).'.lock';
        $handle = @fopen($file, 'c');

        if ($handle === false) {
            throw new RuntimeException("Could not open the ARCA lock file [{$file}].");
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException("Could not lock the ARCA lock file [{$file}].");
            }

            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException("Could not create the ARCA lock directory [{$this->directory}].");
        }
    }
}
