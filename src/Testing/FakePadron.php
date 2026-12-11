<?php

namespace Ceneka\Arca\Testing;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\PadronGateway;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Padron\Taxpayer;

/**
 * An in-memory padrón: the constancia (getPersona_v2) and the persona
 * (ws_sr_padron_a13, getPersona) by CUIT, with scripted failures for the ways
 * the lookups go wrong in ARCA.
 */
final class FakePadron implements PadronGateway
{
    /** @var array<string, Taxpayer> constancia answers */
    public array $people = [];

    /** @var array<string, Taxpayer> ws_sr_padron_a13 answers */
    public array $personas = [];

    /** @var list<string> CUITs asked for the constancia, in order. */
    public array $requests = [];

    /** @var list<string> CUITs asked for ws_sr_padron_a13, in order. */
    public array $requestsA13 = [];

    /** @var list<string> */
    private array $script = [];

    /** @var list<string> */
    private array $scriptA13 = [];

    /**
     * Queue behaviours for the next lookups:
     *  'not_found'       — ARCA has no person with that CUIT
     *  'not_authorized'  — the certificate is not authorized for the service
     *  'timeout'         — fails in transit
     *  'expired_token'   — ARCA rejects the ticket (error 600)
     */
    public function script(string ...$behaviours): self
    {
        array_push($this->script, ...$behaviours);

        return $this;
    }

    /**
     * Same behaviours as script(), for ws_sr_padron_a13.
     */
    public function scriptA13(string ...$behaviours): self
    {
        array_push($this->scriptA13, ...$behaviours);

        return $this;
    }

    public function put(Taxpayer $taxpayer): self
    {
        $this->people[$taxpayer->cuit] = $taxpayer;

        return $this;
    }

    public function putPersona(Taxpayer $persona): self
    {
        $this->personas[$persona->cuit] = $persona;

        return $this;
    }

    public function getPersona(CallContext $context, Credentials $credentials, string $cuit): ?Taxpayer
    {
        $this->requests[] = $cuit;

        return match (array_shift($this->script)) {
            'not_found' => null,
            'not_authorized' => throw new ArcaAuthenticationException('El computador no está autorizado para acceder al servicio ws_sr_constancia_inscripcion.', 'soap:Server'),
            'timeout' => throw new ArcaTransportException('getPersona_v2 failed: Error Fetching http headers'),
            'expired_token' => throw new ArcaServiceException([['code' => 600, 'message' => 'Token expirado']]),
            default => $this->people[$cuit] ?? null,
        };
    }

    public function getPersonaA13(CallContext $context, Credentials $credentials, string $cuit): ?Taxpayer
    {
        $this->requestsA13[] = $cuit;

        return match (array_shift($this->scriptA13)) {
            'not_found' => null,
            'not_authorized' => throw new ArcaAuthenticationException('El computador no está autorizado para acceder al servicio ws_sr_padron_a13.', 'soap:Server'),
            'timeout' => throw new ArcaTransportException('getPersona failed: Error Fetching http headers'),
            'expired_token' => throw new ArcaServiceException([['code' => 600, 'message' => 'Token expirado']]),
            default => $this->personas[$cuit] ?? null,
        };
    }
}
