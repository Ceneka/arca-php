<?php

namespace Ceneka\Arca\Soap;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\CallRecorder;
use Ceneka\Arca\Contracts\WsaaGateway;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Recording\CallRecord;
use Ceneka\Arca\Wsaa\IssuedTicket;
use Ceneka\Arca\Wsaa\LoginTicketRequest;
use Psr\Log\LoggerInterface;
use SoapClient;
use SoapFault;
use Throwable;

final class SoapWsaaGateway implements WsaaGateway
{
    private readonly Redactor $redactor;

    public function __construct(
        private readonly SoapClientFactory $clients,
        private readonly CallRecorder $recorder,
        private readonly ArcaOptions $options,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->redactor = new Redactor();
    }

    public function login(CallContext $context, string $certificate, string $privateKey, string $service): IssuedTicket
    {
        $cms = LoginTicketRequest::sign(LoginTicketRequest::xml($service), $certificate, $privateKey);

        $client = null;
        $started = hrtime(true);
        $timeout = ini_set('default_socket_timeout', (string) $this->options->responseTimeout);

        try {
            $client = $this->clients->make('wsaa', $context->environment);
            $response = $client->loginCms(['in0' => $cms]);

            $xml = $this->loginCmsReturn($response);

            if ($xml === null) {
                $this->recordCall($context, $client, CallRecord::OUTCOME_FAULT, 'WSAA returned no loginCmsReturn.', $started);

                throw new ArcaTransportException('WSAA returned no access ticket.');
            }

            try {
                $ticket = IssuedTicket::fromXml($xml);
            } catch (\UnexpectedValueException $e) {
                $this->recordCall($context, $client, CallRecord::OUTCOME_FAULT, $e->getMessage(), $started);

                throw new ArcaTransportException('WSAA returned an unreadable access ticket.', previous: $e);
            }

            $this->recordCall($context, $client, CallRecord::OUTCOME_OK, null, $started);

            return $ticket;
        } catch (SoapFault $fault) {
            $this->recordCall($context, $client, CallRecord::OUTCOME_FAULT, $fault->faultcode.': '.$fault->getMessage(), $started);

            if ($this->isTransportFault($fault)) {
                throw new ArcaTransportException('WSAA unreachable: '.$fault->getMessage(), previous: $fault);
            }

            throw new ArcaAuthenticationException($fault->getMessage(), $fault->faultcode);
        } finally {
            if ($timeout !== false) {
                ini_set('default_socket_timeout', $timeout);
            }
        }
    }

    private function loginCmsReturn(mixed $response): ?string
    {
        $properties = is_object($response) ? get_object_vars($response) : [];
        $xml = $properties['loginCmsReturn'] ?? null;

        return is_string($xml) && $xml !== '' ? $xml : null;
    }

    private function isTransportFault(SoapFault $fault): bool
    {
        return in_array($fault->faultcode, ['HTTP', 'WSDL'], true)
            || str_contains(strtolower($fault->getMessage()), 'could not connect');
    }

    private function recordCall(CallContext $context, ?SoapClient $client, string $outcome, ?string $error, int $started): void
    {
        try {
            $this->recorder->record($context, new CallRecord(
                service: 'wsaa',
                operation: 'loginCms',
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
