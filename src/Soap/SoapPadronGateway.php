<?php

namespace Ceneka\Arca\Soap;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\CallRecorder;
use Ceneka\Arca\Contracts\PadronGateway;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaException;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Padron\Taxpayer;
use Ceneka\Arca\Padron\TaxpayerMapper;
use Ceneka\Arca\Recording\CallRecord;
use Psr\Log\LoggerInterface;
use SoapClient;
use SoapFault;
use Throwable;

final class SoapPadronGateway implements PadronGateway
{
    private readonly Redactor $redactor;

    public function __construct(
        private readonly SoapClientFactory $clients,
        private readonly CallRecorder $recorder,
        private readonly ArcaOptions $options,
        private readonly TaxpayerMapper $mapper = new TaxpayerMapper(),
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->redactor = new Redactor();
    }

    public function getPersona(CallContext $context, Credentials $credentials, string $cuit): ?Taxpayer
    {
        $result = $this->call($context, 'padron', 'getPersona_v2', [
            'token' => $credentials->token,
            'sign' => $credentials->sign,
            'cuitRepresentada' => (int) $credentials->cuit,
            'idPersona' => (int) $cuit,
        ]);

        $personaReturn = $result['personaReturn'] ?? null;

        if (! is_array($personaReturn)) {
            return null;
        }

        return $this->mapper->fromPersonaReturn($personaReturn, $cuit);
    }

    public function getPersonaA13(CallContext $context, Credentials $credentials, string $cuit): ?Taxpayer
    {
        $result = $this->call($context, 'padron_a13', 'getPersona', [
            'token' => $credentials->token,
            'sign' => $credentials->sign,
            'cuitRepresentada' => (int) $credentials->cuit,
            'idPersona' => (int) $cuit,
        ]);

        $persona = $result['personaReturn']['persona'] ?? null;

        if (! is_array($persona)) {
            return null;
        }

        return $this->mapper->fromPersona($persona, $cuit);
    }

    /**
     * The decoded response, or null when ARCA answered with a fault saying
     * there is no such person.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>|null
     */
    private function call(CallContext $context, string $service, string $operation, array $parameters): ?array
    {
        $client = null;
        $started = hrtime(true);
        $timeout = ini_set('default_socket_timeout', (string) $this->options->responseTimeout);

        try {
            $client = $this->clients->make($service, $context->environment);
            $response = $client->__soapCall($operation, [$parameters]);
            $this->recordCall($context, $service, $operation, $client, CallRecord::OUTCOME_OK, null, $started);

            $decoded = json_decode((string) json_encode($response), true);

            return is_array($decoded) ? $decoded : [];
        } catch (SoapFault $fault) {
            $message = $fault->faultcode.': '.$fault->getMessage();

            if (preg_match('/no existe persona/iu', $fault->getMessage())) {
                $this->recordCall($context, $service, $operation, $client, CallRecord::OUTCOME_NOT_FOUND, $message, $started);

                return null;
            }

            $this->recordCall($context, $service, $operation, $client, CallRecord::OUTCOME_FAULT, $message, $started);

            throw $this->translate($fault, $message, $operation);
        } finally {
            if ($timeout !== false) {
                ini_set('default_socket_timeout', $timeout);
            }
        }
    }

    /**
     * Tells apart what the caller can act on: a ticket ARCA rejected (renewed
     * once by ArcaClient, as in WSFE), a certificate that is not authorized
     * for the service, and everything else as a transport failure.
     */
    private function translate(SoapFault $fault, string $message, string $operation): ArcaException
    {
        if (preg_match('/no (?:está |esta )?autorizad|not authorized|notAuthorized/iu', $message)) {
            return new ArcaAuthenticationException($fault->getMessage(), $fault->faultcode);
        }

        if (preg_match('/\b(token|sign|ticket)\b|expir|vencid/i', $message)) {
            return new ArcaServiceException([['code' => 600, 'message' => $fault->getMessage()]]);
        }

        return new ArcaTransportException("{$operation} failed: {$fault->getMessage()}", previous: $fault);
    }

    private function recordCall(CallContext $context, string $service, string $operation, ?SoapClient $client, string $outcome, ?string $error, int $started): void
    {
        try {
            $this->recorder->record($context, new CallRecord(
                service: $service,
                operation: $operation,
                outcome: $outcome,
                request: $this->redactor->redact($client?->__getLastRequest()),
                response: $this->redactor->redact($client?->__getLastResponse()),
                error: $error,
                durationMs: (int) ((hrtime(true) - $started) / 1_000_000),
            ));
        } catch (Throwable $e) {
            $this->logger?->warning('ARCA call recorder failed; the call is unaffected.', [
                'reason' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
