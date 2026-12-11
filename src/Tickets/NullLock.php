<?php

namespace Ceneka\Arca\Tickets;

/**
 * No locking. Correct for a single process; with several workers use a real
 * implementation, or WSAA may answer "already authenticated" on a renewal.
 */
final class NullLock implements Lock
{
    public function synchronized(string $key, callable $callback): mixed
    {
        return $callback();
    }
}
