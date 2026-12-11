<?php

namespace Ceneka\Arca;

use InvalidArgumentException;

/**
 * Everything the client needs to talk to ARCA, with the defaults that work
 * against the real services.
 *
 * Endpoints and WSDL paths can be overridden per environment and per service;
 * {@see Environment} keeps the official hosts. The WSDLs shipped with the
 * package are homologación copies and only their bindings matter: the
 * `location` is set from the environment on every client.
 */
final readonly class ArcaOptions
{
    public const DEFAULT_SSL_CIPHERS = 'ECDHE-RSA-AES256-GCM-SHA384:ECDHE-RSA-AES128-GCM-SHA256';

    /**
     * @param  array<string, array<string, string>>  $endpoints  per environment, per service (wsaa, wsfe, padron, padron_a13); e.g. ['testing' => ['wsaa' => 'https://...']]
     * @param  array<string, string>  $wsdlPaths  per service (wsaa, wsfe, padron, padron_a13)
     * @param  string  $sslCiphers  TLS cipher list: production WSFEv1 negotiates a 1024-bit DHE key that OpenSSL 3 rejects, so only ECDHE suites are allowed
     * @param  int  $connectionTimeout  seconds to open the TCP connection
     * @param  int  $responseTimeout  seconds to wait for the response
     * @param  int  $ticketRefreshMarginMinutes  renew an access ticket this many minutes before it expires
     * @param  int  $ticketTtlSeconds  expected lifetime of an access ticket (WSAA issues about 12 hours); WSAA's dates are authoritative, this is for hosts that plan renewals
     * @param  string  $padronService  WSAA service name for the constancia
     * @param  string  $padronA13Service  WSAA service name for the persona
     * @param  int  $taxpayerCacheSeconds  seconds a found taxpayer is cached
     */
    public function __construct(
        public array $endpoints = [],
        public array $wsdlPaths = [],
        public string $sslCiphers = self::DEFAULT_SSL_CIPHERS,
        public int $connectionTimeout = 15,
        public int $responseTimeout = 45,
        public int $ticketRefreshMarginMinutes = 15,
        public int $ticketTtlSeconds = 43200,
        public string $padronService = 'ws_sr_constancia_inscripcion',
        public string $padronA13Service = 'ws_sr_padron_a13',
        public int $taxpayerCacheSeconds = 86400,
    ) {}

    public function wsaaUrl(Environment $environment): string
    {
        return $this->endpoints[$environment->value]['wsaa'] ?? $environment->wsaaUrl();
    }

    public function wsfeUrl(Environment $environment): string
    {
        return $this->endpoints[$environment->value]['wsfe'] ?? $environment->wsfeUrl();
    }

    public function padronUrl(Environment $environment): string
    {
        return $this->endpoints[$environment->value]['padron'] ?? $environment->padronUrl();
    }

    public function padronA13Url(Environment $environment): string
    {
        return $this->endpoints[$environment->value]['padron_a13'] ?? $environment->padronA13Url();
    }

    /**
     * The WSDL file for a service: the override, or the copy shipped with the
     * package.
     *
     * @param  'wsaa'|'wsfe'|'padron'|'padron_a13'  $service
     */
    public function wsdl(string $service): string
    {
        return $this->wsdlPaths[$service] ?? self::defaultWsdl($service);
    }

    /**
     * @param  'wsaa'|'wsfe'|'padron'|'padron_a13'  $service
     */
    private static function defaultWsdl(string $service): string
    {
        $file = match ($service) {
            'wsaa' => 'wsaa.wsdl',
            'wsfe' => 'wsfev1.wsdl',
            'padron' => 'ws_sr_constancia_inscripcion.wsdl',
            'padron_a13' => 'ws_sr_padron_a13.wsdl',
            default => throw new InvalidArgumentException("Unknown ARCA service [{$service}]."),
        };

        return dirname(__DIR__).'/resources/wsdl/'.$file;
    }
}
