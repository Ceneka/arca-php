<?php

namespace Ceneka\Arca\Tests\Support;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\WsfeGateway;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Wsfe\CaeResult;
use Ceneka\Arca\Wsfe\VoucherInfo;

/**
 * Wraps a WsfeGateway and records the context of every call, to assert the
 * metadata ArcaClient passes through.
 */
final class RecordingWsfeGateway implements WsfeGateway
{
    /** @var list<CallContext> */
    public array $contexts = [];

    public function __construct(private readonly WsfeGateway $inner) {}

    public function dummy(Environment $environment): array
    {
        return $this->inner->dummy($environment);
    }

    public function lastAuthorized(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType): int
    {
        $this->contexts[] = $context;

        return $this->inner->lastAuthorized($context, $credentials, $pointOfSale, $voucherType);
    }

    public function requestCae(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, array $detail): CaeResult
    {
        $this->contexts[] = $context;

        return $this->inner->requestCae($context, $credentials, $pointOfSale, $voucherType, $detail);
    }

    public function consult(CallContext $context, Credentials $credentials, int $pointOfSale, int $voucherType, int $number): ?VoucherInfo
    {
        $this->contexts[] = $context;

        return $this->inner->consult($context, $credentials, $pointOfSale, $voucherType, $number);
    }

    public function pointsOfSale(CallContext $context, Credentials $credentials): array
    {
        $this->contexts[] = $context;

        return $this->inner->pointsOfSale($context, $credentials);
    }
}
