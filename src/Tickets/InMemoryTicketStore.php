<?php

namespace Ceneka\Arca\Tickets;

use Ceneka\Arca\Wsaa\IssuedTicket;

/**
 * Keeps tickets in the process memory. Good for tests and single-process
 * scripts; a web application with several workers needs a shared store.
 */
final class InMemoryTicketStore implements TicketStore
{
    /** @var array<string, IssuedTicket> */
    private array $tickets = [];

    public function get(string $identity, string $service): ?IssuedTicket
    {
        return $this->tickets[$this->key($identity, $service)] ?? null;
    }

    public function put(string $identity, string $service, IssuedTicket $ticket): void
    {
        $this->tickets[$this->key($identity, $service)] = $ticket;
    }

    public function forget(string $identity, string $service): void
    {
        unset($this->tickets[$this->key($identity, $service)]);
    }

    private function key(string $identity, string $service): string
    {
        return $identity."\0".$service;
    }
}
