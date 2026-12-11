<?php

namespace Ceneka\Arca\Soap;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\CallRecorder;
use Ceneka\Arca\Contracts\WsfeGateway;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Recording\CallRecord;
use Ceneka\Arca\Wsfe\CaeResult;
use Ceneka\Arca\Wsfe\VoucherInfo;
use Psr\Log\LoggerInterface;
use SoapClient;
use SoapFault;
use Throwable;

final class SoapWsfeGateway implements WsfeGateway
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

    public function dummy(Environment $environment): array
    {
        $result = $this->call(new CallContext($environment), 'FEDummy', []);

        return [
            'AppServer' => (string) ($result['AppServer'] ?? ''),
            'DbServer' => (string) ($result['DbServer'] ?? ''),
            'AuthServer' => (string) ($result['AuthServer'] ?? ''),
        ];
    }

    public function lastAuthorized(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType): int
    {
        $result = $this->call($context, 'FECompUltimoAutorizado', [
            'Auth' => $credentials->toAuth(),
            'PtoVta' => $pointOfSale,
            'CbteTipo' => $voucherType,
        ]);

        $this->throwOnErrors($result);

        return (int) ($result['CbteNro'] ?? 0);
    }

    public function requestCae(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, array $detail): CaeResult
    {
        $result = $this->call($context, 'FECAESolicitar', [
            'Auth' => $credentials->toAuth(),
            'FeCAEReq' => [
                'FeCabReq' => ['CantReg' => 1, 'PtoVta' => $pointOfSale, 'CbteTipo' => $voucherType],
                'FeDetReq' => ['FECAEDetRequest' => [$detail]],
            ],
        ]);

        $detailResponse = $this->get($result, 'FeDetResp', 'FECAEDetResponse', 0);
        $detailResponse = is_array($detailResponse) ? $detailResponse : [];
        $header = $this->get($result, 'FeCabResp');
        $header = is_array($header) ? $header : [];

        return new CaeResult(
            result: (string) ($detailResponse['Resultado'] ?? $header['Resultado'] ?? 'R'),
            cae: $this->string($detailResponse['CAE'] ?? null),
            caeExpiresOn: $this->date($detailResponse['CAEFchVto'] ?? null),
            observations: $this->messages($this->get($detailResponse, 'Observaciones', 'Obs')),
            errors: $this->messages($this->get($result, 'Errors', 'Err')),
            events: $this->messages($this->get($result, 'Events', 'Evt')),
        );
    }

    public function consult(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, int $number): ?VoucherInfo
    {
        $result = $this->call($context, 'FECompConsultar', [
            'Auth' => $credentials->toAuth(),
            'FeCompConsReq' => ['CbteTipo' => $voucherType, 'CbteNro' => $number, 'PtoVta' => $pointOfSale],
        ]);

        $errors = $this->messages($this->get($result, 'Errors', 'Err'));

        if ($this->hasCode($errors, 602)) {
            return null;
        }

        if ($errors !== []) {
            throw new ArcaServiceException($errors);
        }

        $voucher = $this->get($result, 'ResultGet');

        if (! is_array($voucher)) {
            throw new ArcaTransportException('FECompConsultar returned no voucher.');
        }

        return new VoucherInfo(
            number: (int) ($voucher['CbteDesde'] ?? 0),
            documentType: (int) ($voucher['DocTipo'] ?? 0),
            documentNumber: (string) ($voucher['DocNro'] ?? ''),
            date: (string) $this->date($voucher['CbteFch'] ?? null),
            total: number_format((float) ($voucher['ImpTotal'] ?? 0), 2, '.', ''),
            cae: $this->string($voucher['CodAutorizacion'] ?? null),
            caeExpiresOn: $this->date($voucher['FchVto'] ?? null),
            result: (string) ($voucher['Resultado'] ?? ''),
            observations: $this->messages($this->get($voucher, 'Observaciones', 'Obs')),
        );
    }

    public function pointsOfSale(CallContext $context, Credentials $credentials): array
    {
        $result = $this->call($context, 'FEParamGetPtosVenta', ['Auth' => $credentials->toAuth()]);

        $errors = $this->messages($this->get($result, 'Errors', 'Err'));

        if ($this->hasCode($errors, 602)) {
            return [];
        }

        if ($errors !== []) {
            throw new ArcaServiceException($errors);
        }

        $positions = $this->get($result, 'ResultGet', 'PtoVenta');
        $positions = is_array($positions) ? $positions : [];

        $pointsOfSale = [];

        foreach ($positions as $position) {
            if (! is_array($position)) {
                continue;
            }

            $deactivatedOn = $position['FchBaja'] ?? 'NULL';

            $pointsOfSale[] = [
                'number' => (int) ($position['Nro'] ?? 0),
                'emission_type' => (string) ($position['EmisionTipo'] ?? ''),
                'blocked' => ($position['Bloqueado'] ?? 'N') === 'S',
                'deactivated_on' => is_string($deactivatedOn) && $deactivatedOn !== 'NULL' && $deactivatedOn !== ''
                    ? $this->date($deactivatedOn)
                    : null,
            ];
        }

        return $pointsOfSale;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function call(CallContext $context, string $operation, array $parameters): array
    {
        $client = null;
        $started = hrtime(true);
        $timeout = ini_set('default_socket_timeout', (string) $this->options->responseTimeout);

        try {
            $client = $this->clients->make('wsfe', $context->environment);
            $response = $client->__soapCall($operation, [$parameters]);
            $this->recordCall($context, $operation, $client, CallRecord::OUTCOME_OK, null, $started);

            $properties = is_object($response) ? get_object_vars($response) : [];
            $decoded = json_decode((string) json_encode($properties[$operation.'Result'] ?? null), true);

            return is_array($decoded) ? $decoded : [];
        } catch (SoapFault $fault) {
            $this->recordCall($context, $operation, $client, CallRecord::OUTCOME_FAULT, $fault->faultcode.': '.$fault->getMessage(), $started);

            throw new ArcaTransportException("{$operation} failed: {$fault->getMessage()}", previous: $fault);
        } finally {
            if ($timeout !== false) {
                ini_set('default_socket_timeout', $timeout);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function throwOnErrors(array $result): void
    {
        $errors = $this->messages($this->get($result, 'Errors', 'Err'));

        if ($errors !== []) {
            throw new ArcaServiceException($errors);
        }
    }

    /**
     * @param  list<array{code: int, message: string}>  $messages
     */
    private function hasCode(array $messages, int $code): bool
    {
        foreach ($messages as $message) {
            if ($message['code'] === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{code: int, message: string}>
     */
    private function messages(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $messages = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $messages[] = [
                'code' => (int) ($item['Code'] ?? 0),
                'message' => (string) ($item['Msg'] ?? ''),
            ];
        }

        return $messages;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) !== 8) {
            return null;
        }

        return substr($value, 0, 4).'-'.substr($value, 4, 2).'-'.substr($value, 6, 2);
    }

    private function string(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = (string) $value;

        return $string === '' ? null : $string;
    }

    /**
     * Read a nested value, returning null when any step is missing.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function get(array $data, int|string ...$path): mixed
    {
        $value = $data;

        foreach ($path as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }

    private function recordCall(CallContext $context, string $operation, ?SoapClient $client, string $outcome, ?string $error, int $started): void
    {
        try {
            $this->recorder->record($context, new CallRecord(
                service: 'wsfe',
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
