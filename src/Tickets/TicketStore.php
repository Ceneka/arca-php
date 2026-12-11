<?php

namespace Ceneka\Arca\Tickets;

use Ceneka\Arca\Wsaa\IssuedTicket;

/**
 * Where access tickets are kept between calls (and between processes).
 *
 * A ticket lasts about twelve hours and WSAA refuses to issue a new one while
 * a valid ticket exists, so the store is what makes the client usable from a
 * web request, a queue worker and a cron job at the same time. Implementations
 * hold the token and the sign: keep them private, as they authorize vouchers.
 */
interface TicketStore
{
    public function get(string $identity, string $service): ?IssuedTicket;

    public function put(string $identity, string $service, IssuedTicket $ticket): void;

    public function forget(string $identity, string $service): void;
}
