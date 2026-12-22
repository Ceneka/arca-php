<?php

namespace Ceneka\Arca\Tickets;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\WsaaGateway;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Identity;
use Ceneka\Arca\Wsaa\IssuedTicket;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Hands out WSAA credentials. One ticket per identity and service is stored
 * and reused until shortly before it expires; renewal happens under a lock
 * because WSAA refuses a burst of login requests.
 */
final class TicketManager
{
    public function __construct(
        private readonly WsaaGateway $wsaa,
        private readonly TicketStore $store,
        private readonly Lock $lock,
        private readonly ArcaOptions $options,
    ) {}

    /**
     * The credentials for one service, reused from the store when the ticket
     * is still usable (and, unusually, when WSAA says a valid ticket already
     * exists).
     *
     * The optional $now replaces the system clock, for tests. $metadata reaches
     * the call recorder when a login is needed.
     *
     * @param  array<string, mixed>  $metadata
     *
     * @throws ArcaAuthenticationException
     */
    public function credentials(Identity $identity, string $service = 'wsfe', ?DateTimeInterface $now = null, array $metadata = []): Credentials
    {
        $stored = $this->store->get($identity->key, $service);

        if ($stored !== null && $this->isUsable($stored, $now)) {
            return $this->toCredentials($stored, $identity);
        }

        /** @var Credentials $credentials */
        $credentials = $this->lock->synchronized($this->lockKey($identity, $service), function () use ($identity, $service, $now, $metadata): Credentials {
            // Another process may have renewed the ticket while this one
            // waited for the lock; use its ticket instead of asking again.
            // The clock is read here so a long wait cannot resurrect a ticket
            // that expired in the meantime.
            $now = $now ?? new DateTimeImmutable();
            $stored = $this->store->get($identity->key, $service);

            if ($stored !== null && $this->isUsable($stored, $now)) {
                return $this->toCredentials($stored, $identity);
            }

            if (! $identity->hasCredentials()) {
                throw new ArcaAuthenticationException('The identity has no certificate and private key yet.');
            }

            try {
                $issued = $this->wsaa->login(
                    new CallContext($identity->environment, $metadata),
                    $identity->certificate,
                    $identity->privateKey,
                    $service,
                );
            } catch (ArcaAuthenticationException $e) {
                // WSAA refuses a new ticket shortly after issuing one. If the
                // stored ticket has not actually expired, keep using it.
                if ($e->isAlreadyAuthenticated() && $stored !== null && ! $stored->isExpired($now)) {
                    return $this->toCredentials($stored, $identity);
                }

                throw $e;
            }

            $this->store->put($identity->key, $service, $issued);

            return $this->toCredentials($issued, $identity);
        });

        return $credentials;
    }

    /**
     * Drop the stored ticket after ARCA rejected it, so the next call logs in
     * again.
     */
    public function forget(Identity $identity, string $service = 'wsfe'): void
    {
        $this->store->forget($identity->key, $service);
    }

    private function isUsable(IssuedTicket $ticket, ?DateTimeInterface $now): bool
    {
        return $ticket->isUsable($now ?? new DateTimeImmutable(), $this->options->ticketRefreshMarginMinutes);
    }

    private function toCredentials(IssuedTicket $ticket, Identity $identity): Credentials
    {
        return new Credentials($ticket->token, $ticket->sign, $identity->cuit);
    }

    private function lockKey(Identity $identity, string $service): string
    {
        return "arca:ticket:{$identity->key}:{$service}";
    }
}
