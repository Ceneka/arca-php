<?php

namespace Ceneka\Arca;

use Ceneka\Arca\Contracts\CallRecorder;
use Ceneka\Arca\Contracts\PadronGateway;
use Ceneka\Arca\Contracts\WsfeGateway;
use Ceneka\Arca\Exceptions\ArcaException;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Padron\Taxpayer;
use Ceneka\Arca\Padron\TaxpayerMapper;
use Ceneka\Arca\Recording\NullCallRecorder;
use Ceneka\Arca\Soap\SoapClientFactory;
use Ceneka\Arca\Soap\SoapPadronGateway;
use Ceneka\Arca\Soap\SoapWsaaGateway;
use Ceneka\Arca\Soap\SoapWsfeGateway;
use Ceneka\Arca\Tickets\InMemoryTicketStore;
use Ceneka\Arca\Tickets\Lock;
use Ceneka\Arca\Tickets\NullLock;
use Ceneka\Arca\Tickets\TicketManager;
use Ceneka\Arca\Tickets\TicketStore;
use Ceneka\Arca\Wsfe\CaeResult;
use Ceneka\Arca\Wsfe\VoucherInfo;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * WSFEv1 and the taxpayer lookup for one identity (one CUIT, certificate and
 * private key in one environment).
 *
 * The client owns the WSAA tickets: every operation gets a stored credential
 * and, when ARCA rejects it with error 600, drops it and retries the call
 * once. FECAESolicitar is never retried after a transport failure: ARCA may
 * have authorized the voucher, so the caller must reconcile with
 * {@see consult()}.
 */
final class ArcaClient
{
    public function __construct(
        private readonly Identity $identity,
        private readonly WsfeGateway $wsfe,
        private readonly PadronGateway $padron,
        private readonly TicketManager $tickets,
        private readonly ArcaOptions $options = new ArcaOptions(),
        private readonly ?CacheInterface $cache = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Wire the real SOAP gateways. The defaults are the safe ones: tickets in
     * memory and no locking are only right for a single process, so a web
     * application should pass a shared TicketStore and a real Lock.
     */
    public static function create(
        Identity $identity,
        ?ArcaOptions $options = null,
        ?TicketStore $ticketStore = null,
        ?Lock $lock = null,
        ?CallRecorder $recorder = null,
        ?CacheInterface $cache = null,
        ?LoggerInterface $logger = null,
    ): self {
        $options ??= new ArcaOptions();
        $recorder ??= new NullCallRecorder();

        $clients = new SoapClientFactory($options);

        $tickets = new TicketManager(
            new SoapWsaaGateway($clients, $recorder, $options, $logger),
            $ticketStore ?? new InMemoryTicketStore(),
            $lock ?? new NullLock(),
            $options,
        );

        return new self(
            $identity,
            new SoapWsfeGateway($clients, $recorder, $options, $logger),
            new SoapPadronGateway($clients, $recorder, $options, new TaxpayerMapper(), $logger),
            $tickets,
            $options,
            $cache,
            $logger,
        );
    }

    public function identity(): Identity
    {
        return $this->identity;
    }

    public function tickets(): TicketManager
    {
        return $this->tickets;
    }

    /**
     * The WSFEv1 health check. It needs no certificate.
     *
     * @return array{AppServer: string, DbServer: string, AuthServer: string}
     */
    public function dummy(): array
    {
        return $this->wsfe->dummy($this->identity->environment);
    }

    /**
     * The last authorized number on a sequence (point of sale + voucher
     * type). The next voucher goes on number + 1.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function lastAuthorized(int $pointOfSale, int $voucherType, array $metadata = []): int
    {
        return $this->withCredentials(fn (Credentials $credentials): int => $this->wsfe->lastAuthorized(
            $this->context($metadata),
            $credentials,
            $pointOfSale,
            $voucherType,
        ), $metadata);
    }

    /**
     * Look up a voucher by its number. Null means ARCA has no record of it
     * (error 602).
     *
     * @param  array<string, mixed>  $metadata
     */
    public function consult(int $pointOfSale, int $voucherType, int $number, array $metadata = []): ?VoucherInfo
    {
        return $this->withCredentials(fn (Credentials $credentials): ?VoucherInfo => $this->wsfe->consult(
            $this->context($metadata),
            $credentials,
            $pointOfSale,
            $voucherType,
            $number,
        ), $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return list<array{number: int, emission_type: string, blocked: bool, deactivated_on: ?string}>
     */
    public function pointsOfSale(array $metadata = []): array
    {
        return $this->withCredentials(fn (Credentials $credentials): array => $this->wsfe->pointsOfSale(
            $this->context($metadata),
            $credentials,
        ), $metadata);
    }

    /**
     * Ask ARCA to authorize one voucher.
     *
     * ARCA's rejections come back as a CaeResult. When the access ticket is
     * rejected (error 600) the call was not processed, so the ticket is
     * dropped and the same request is sent exactly once more.
     *
     * A transport failure throws. That means the outcome is unknown: ARCA may
     * have authorized the voucher. Never resend blindly; call consult() with
     * the same point of sale, voucher type and number to find out.
     *
     * @param  array<string, mixed>  $detail  One FECAEDetRequest.
     * @param  array<string, mixed>  $metadata
     */
    public function requestCae(int $pointOfSale, int $voucherType, array $detail, array $metadata = []): CaeResult
    {
        $send = fn (): CaeResult => $this->wsfe->requestCae(
            $this->context($metadata),
            $this->tickets->credentials($this->identity, metadata: $metadata),
            $pointOfSale,
            $voucherType,
            $detail,
        );

        $result = $send();

        // A rejected ticket means the request was not processed; retry once.
        if ($result->hasError(600)) {
            $this->tickets->forget($this->identity);
            $result = $send();
        }

        return $result;
    }

    /**
     * Look up a taxpayer by CUIT with this identity's certificate. The
     * constancia is the source; when it lacks name or address,
     * ws_sr_padron_a13 fills them. If that persona read fails, the constancia
     * answer is returned as it is. Found taxpayers are cached per identity and
     * CUIT (each certificate only sees what it may read), except when the
     * persona read failed, so that the next lookup tries it again; a missing
     * one is not cached.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function taxpayer(string $cuit, array $metadata = []): ?Taxpayer
    {
        $cacheKey = $this->taxpayerCacheKey($cuit);

        if ($this->cache !== null) {
            try {
                $cached = $this->cache->get($cacheKey);

                if ($cached instanceof Taxpayer) {
                    return $cached;
                }
            } catch (Throwable $e) {
                $this->logger?->warning('The ARCA taxpayer cache could not be read; ignoring it.', [
                    'reason' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $constancia = $this->withCredentials(
            fn (Credentials $credentials): ?Taxpayer => $this->padron->getPersona(
                $this->context($metadata),
                $credentials,
                $cuit,
            ),
            $metadata,
            $this->options->padronService,
        );

        if ($constancia === null) {
            return null;
        }

        $taxpayer = $constancia;
        $cacheable = true;

        if (! $constancia->isComplete()) {
            try {
                $persona = $this->withCredentials(
                    fn (Credentials $credentials): ?Taxpayer => $this->padron->getPersonaA13(
                        $this->context($metadata),
                        $credentials,
                        $cuit,
                    ),
                    $metadata,
                    $this->options->padronA13Service,
                );

                if ($persona !== null) {
                    $taxpayer = $constancia->completedBy($persona);
                }
            } catch (ArcaException $e) {
                $cacheable = false;

                $this->logger?->warning('ws_sr_padron_a13 did not complete a taxpayer lookup; answering with the constancia only.', [
                    'identity' => $this->identity->key,
                    'reason' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if ($cacheable && $this->cache !== null) {
            try {
                $this->cache->set($cacheKey, $taxpayer, $this->options->taxpayerCacheSeconds);
            } catch (Throwable $e) {
                $this->logger?->warning('The ARCA taxpayer could not be cached; ignoring it.', [
                    'reason' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return $taxpayer;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function context(array $metadata): CallContext
    {
        return new CallContext($this->identity->environment, $metadata);
    }

    /**
     * Run a call with credentials, and once more after dropping a ticket ARCA
     * rejected (error 600). Any other error is final.
     *
     * @template T
     *
     * @param  callable(Credentials): T  $call
     * @param  array<string, mixed>  $metadata
     * @return T
     */
    private function withCredentials(callable $call, array $metadata, string $service = 'wsfe'): mixed
    {
        try {
            return $call($this->tickets->credentials($this->identity, $service, metadata: $metadata));
        } catch (ArcaServiceException $e) {
            if (! $e->hasCode(600)) {
                throw $e;
            }

            $this->tickets->forget($this->identity, $service);

            return $call($this->tickets->credentials($this->identity, $service, metadata: $metadata));
        }
    }

    private function taxpayerCacheKey(string $cuit): string
    {
        // PSR-16 reserves {}()/\@: in keys; a hash of the identity keeps the
        // key stable and free of them (the CUIT is digits only).
        return 'arca.taxpayer.'.substr(hash('sha256', $this->identity->key), 0, 16).'.'.$cuit;
    }
}
