<?php

namespace Ceneka\Arca\Testing;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\WsfeGateway;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Wsfe\CaeResult;
use Ceneka\Arca\Wsfe\VoucherInfo;
use DateTimeImmutable;

/**
 * An in-memory WSFEv1: keeps numbering per point of sale and voucher type,
 * authorizes vouchers, and can be scripted to fail in the ways ARCA does.
 */
final class FakeWsfe implements WsfeGateway
{
    /** @var array<string, int> */
    public array $last = [];

    /** @var array<string, VoucherInfo> */
    public array $vouchers = [];

    /** @var list<array{point_of_sale: int, voucher_type: int, detail: array<string, mixed>}> */
    public array $requests = [];

    public bool $down = false;

    private int $caeSeed = 76000000000000;

    /** @var list<string|array{0: string, 1: int, 2: string}> */
    private array $script = [];

    /** @var list<string> */
    private array $queryScript = [];

    /**
     * Queue behaviours for the next FECAESolicitar calls:
     *  'timeout'                 — fails in transit, nothing authorized
     *  'authorize_then_timeout'  — authorizes, then the answer is lost
     *  ['reject', code, message] — voucher rejected with an observation
     *  ['error', code, message]  — request-level error (e.g. 500, 600)
     *
     * @param  string|array{0: string, 1: int, 2: string}  ...$behaviours
     */
    public function script(string|array ...$behaviours): self
    {
        array_push($this->script, ...$behaviours);

        return $this;
    }

    /**
     * Queue behaviours for the next query calls (lastAuthorized, consult,
     * pointsOfSale and dummy):
     *  'expired_token' — ARCA rejects the access ticket (error 600)
     *  'timeout'       — fails in transit
     */
    public function scriptQuery(string ...$behaviours): self
    {
        array_push($this->queryScript, ...$behaviours);

        return $this;
    }

    /**
     * Simulate a voucher issued from somewhere else (e.g. ARCA's portal).
     */
    public function issueElsewhere(int $pointOfSale, int $type, string $docNumber = '20301112220', string $total = '1.00'): int
    {
        $number = ($this->last["{$pointOfSale}:{$type}"] ?? 0) + 1;
        $this->last["{$pointOfSale}:{$type}"] = $number;
        $this->vouchers["{$pointOfSale}:{$type}:{$number}"] = new VoucherInfo(
            $number,
            80,
            $docNumber,
            $this->today(),
            $total,
            (string) $this->caeSeed++,
            $this->inDays(10),
            'A',
        );

        return $number;
    }

    public function dummy(Environment $environment): array
    {
        $this->failIfDown();
        $this->consumeQueryScript();

        return ['AppServer' => 'OK', 'DbServer' => 'OK', 'AuthServer' => 'OK'];
    }

    public function lastAuthorized(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType): int
    {
        $this->failIfDown();
        $this->consumeQueryScript();

        return $this->last["{$pointOfSale}:{$voucherType}"] ?? 0;
    }

    public function requestCae(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, array $detail): CaeResult
    {
        $this->failIfDown();
        $this->requests[] = ['point_of_sale' => $pointOfSale, 'voucher_type' => $voucherType, 'detail' => $detail];
        $behaviour = array_shift($this->script);

        if ($behaviour === 'timeout') {
            throw new ArcaTransportException('FECAESolicitar failed: Error Fetching http headers');
        }

        if (is_array($behaviour) && $behaviour[0] === 'error') {
            return new CaeResult('R', null, null, [], [['code' => $behaviour[1], 'message' => $behaviour[2]]]);
        }

        $key = "{$pointOfSale}:{$voucherType}";
        $expected = ($this->last[$key] ?? 0) + 1;

        if ((int) ($detail['CbteDesde'] ?? 0) !== $expected) {
            return new CaeResult('R', null, null, [], [['code' => 10016, 'message' => "El numero o fecha del comprobante no se corresponde con el proximo a autorizar. Consultar metodo FECompUltimoAutorizado. Proximo: {$expected}"]]);
        }

        if (is_array($behaviour) && $behaviour[0] === 'reject') {
            return new CaeResult('R', null, null, [['code' => $behaviour[1], 'message' => $behaviour[2]]]);
        }

        $cae = (string) $this->caeSeed++;
        $expires = $this->inDays(10);
        $this->last[$key] = $expected;
        $this->vouchers["{$key}:{$expected}"] = new VoucherInfo(
            $expected,
            (int) ($detail['DocTipo'] ?? 0),
            (string) ($detail['DocNro'] ?? ''),
            $this->formatDate((string) ($detail['CbteFch'] ?? '')),
            number_format((float) ($detail['ImpTotal'] ?? 0), 2, '.', ''),
            $cae,
            $expires,
            'A',
        );

        if ($behaviour === 'authorize_then_timeout') {
            throw new ArcaTransportException('FECAESolicitar failed: Error Fetching http headers');
        }

        return new CaeResult('A', $cae, $expires);
    }

    public function consult(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, int $number): ?VoucherInfo
    {
        $this->failIfDown();
        $this->consumeQueryScript();

        return $this->vouchers["{$pointOfSale}:{$voucherType}:{$number}"] ?? null;
    }

    public function pointsOfSale(CallContext $context, Credentials $credentials): array
    {
        $this->failIfDown();
        $this->consumeQueryScript();

        return [['number' => 3, 'emission_type' => 'CAE - Facturación Electrónica Exento WS', 'blocked' => false, 'deactivated_on' => null]];
    }

    private function failIfDown(): void
    {
        if ($this->down) {
            throw new ArcaTransportException('Could not connect to host');
        }
    }

    private function consumeQueryScript(): void
    {
        $behaviour = array_shift($this->queryScript);

        if ($behaviour === 'expired_token') {
            throw new ArcaServiceException([['code' => 600, 'message' => 'Token expirado']]);
        }

        if ($behaviour === 'timeout') {
            throw new ArcaTransportException('Could not connect to host');
        }
    }

    private function today(): string
    {
        return (new DateTimeImmutable())->format('Y-m-d');
    }

    private function inDays(int $days): string
    {
        return (new DateTimeImmutable())->modify("+{$days} days")->format('Y-m-d');
    }

    private function formatDate(string $date): string
    {
        return strlen($date) === 8
            ? substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2)
            : $date;
    }
}
