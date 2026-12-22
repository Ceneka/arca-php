<?php

namespace Ceneka\Arca\Testing;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\WsaaGateway;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Wsaa\IssuedTicket;
use DateInterval;
use DateTimeImmutable;

/**
 * An in-memory WSAA for tests: issues a ticket per login and can be scripted
 * to fail the ways WSAA does.
 */
final class FakeWsaa implements WsaaGateway
{
    public int $logins = 0;

    /** The context of the last login, as the call recorder would see it. */
    public ?CallContext $lastContext = null;

    /** @var list<string> */
    private array $script = [];

    private DateTimeImmutable $now;

    public function __construct(
        private readonly int $ttlSeconds = 43200,
        ?DateTimeImmutable $now = null,
    ) {
        $this->now = $now ?? new DateTimeImmutable();
    }

    /**
     * Queue behaviours for the next logins:
     *  'already_authenticated' — WSAA refuses because a valid ticket exists
     *  'not_authorized'        — the certificate is not delegated to the service
     *  'timeout'               — fails in transit
     */
    public function script(string ...$behaviours): self
    {
        array_push($this->script, ...$behaviours);

        return $this;
    }

    public function login(CallContext $context, string $certificate, string $privateKey, string $service): IssuedTicket
    {
        $this->logins++;
        $this->lastContext = $context;
        $behaviour = array_shift($this->script);

        if ($behaviour === 'already_authenticated') {
            throw new ArcaAuthenticationException(
                'El CEE ya posee un TA valido para el acceso al WSN solicitado.',
                'ns1:coe.alreadyAuthenticated',
            );
        }

        if ($behaviour === 'not_authorized') {
            throw new ArcaAuthenticationException(
                'Computador no autorizado a acceder al servicio solicitado.',
                'soap:Server',
            );
        }

        if ($behaviour === 'timeout') {
            throw new ArcaTransportException('WSAA unreachable: Error Fetching http headers');
        }

        return new IssuedTicket(
            "token-{$this->logins}",
            "sign-{$this->logins}",
            $this->now,
            $this->now->add(new DateInterval("PT{$this->ttlSeconds}S")),
        );
    }
}
