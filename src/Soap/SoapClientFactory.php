<?php

namespace Ceneka\Arca\Soap;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\Environment;
use SoapClient;

/**
 * Builds the SoapClient for each service. The WSDLs are the ones shipped with
 * the package; the endpoint comes from the environment (overridable through
 * ArcaOptions), and TLS keeps peer verification with the ECDHE-only cipher
 * list production needs.
 */
class SoapClientFactory
{
    public function __construct(private readonly ArcaOptions $options) {}

    /**
     * @param  'wsaa'|'wsfe'|'padron'|'padron_a13'  $service
     */
    public function make(string $service, Environment $environment): SoapClient
    {
        $location = $this->location($service, $environment);

        $context = stream_context_create([
            'ssl' => [
                'ciphers' => $this->options->sslCiphers,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        return new SoapClient($this->options->wsdl($service), [
            // The padrón WSDLs are SOAP 1.1; WSAA and WSFEv1 use SOAP 1.2.
            'soap_version' => str_starts_with($service, 'padron') ? SOAP_1_1 : SOAP_1_2,
            'location' => $location,
            'stream_context' => $context,
            'connection_timeout' => $this->options->connectionTimeout,
            'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
            'cache_wsdl' => WSDL_CACHE_BOTH,
            'exceptions' => true,
            'trace' => true,
        ]);
    }

    /**
     * The endpoint a service would be sent to, from the options or the
     * environment defaults.
     *
     * @param  'wsaa'|'wsfe'|'padron'|'padron_a13'  $service
     */
    public function location(string $service, Environment $environment): string
    {
        return match ($service) {
            'wsaa' => $this->options->wsaaUrl($environment),
            'padron' => $this->options->padronUrl($environment),
            'padron_a13' => $this->options->padronA13Url($environment),
            default => $this->options->wsfeUrl($environment),
        };
    }
}
