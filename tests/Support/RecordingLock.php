<?php

namespace Ceneka\Arca\Tests\Support;

use Ceneka\Arca\Tickets\Lock;
use Closure;

/**
 * A lock that records what it was asked to lock and can run a callback just
 * before entering the critical section (to simulate another process).
 */
final class RecordingLock implements Lock
{
    /** @var list<string> */
    public array $keys = [];

    /** @var list<string> */
    public array $entered = [];

    private ?Closure $before = null;

    /**
     * @param  callable(string): void  $callback
     */
    public function before(callable $callback): self
    {
        $this->before = Closure::fromCallable($callback);

        return $this;
    }

    public function synchronized(string $key, callable $callback): mixed
    {
        $this->keys[] = $key;

        if ($this->before !== null) {
            ($this->before)($key);
        }

        $this->entered[] = $key;

        return $callback();
    }
}
