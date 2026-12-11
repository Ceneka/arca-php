<?php

namespace Ceneka\Arca\Contracts;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Wsfe\CaeResult;
use Ceneka\Arca\Wsfe\VoucherInfo;

/**
 * The WSFEv1 operations this client needs. Query methods throw
 * ArcaServiceException when ARCA answers with errors; every method throws
 * ArcaTransportException when the call does not complete.
 */
interface WsfeGateway
{
    /**
     * @return array{AppServer: string, DbServer: string, AuthServer: string}
     */
    public function dummy(Environment $environment): array;

    /**
     * @throws ArcaServiceException
     * @throws ArcaTransportException
     */
    public function lastAuthorized(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType): int;

    /**
     * Ask for a CAE for one voucher. ARCA's answer, including rejections,
     * comes back as a CaeResult.
     *
     * A transport failure is NOT a rejection: the voucher may have been
     * authorized. Reconcile with {@see consult()}.
     *
     * @param  array<string, mixed>  $detail  One FECAEDetRequest.
     *
     * @throws ArcaTransportException
     */
    public function requestCae(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, array $detail): CaeResult;

    /**
     * Look up an issued voucher. Returns null when ARCA has no voucher with
     * that number (error 602).
     *
     * @throws ArcaServiceException
     * @throws ArcaTransportException
     */
    public function consult(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, int $number): ?VoucherInfo;

    /**
     * @return list<array{number: int, emission_type: string, blocked: bool, deactivated_on: ?string}>
     *
     * @throws ArcaServiceException
     * @throws ArcaTransportException
     */
    public function pointsOfSale(CallContext $context, Credentials $credentials): array;
}
