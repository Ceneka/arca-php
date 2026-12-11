<?php

namespace Ceneka\Arca\Tickets;

/**
 * Serializes work with a key across processes. TicketManager uses it around
 * WSAA logins: WSAA refuses a burst of login requests for the same ticket.
 *
 * @phpstan-type LockCallback callable(): mixed
 */
interface Lock
{
    /**
     * @param  callable(): mixed  $callback
     */
    public function synchronized(string $key, callable $callback): mixed;
}
