<?php

namespace Ceneka\Arca\Wsfe;

/**
 * A voucher as FECompConsultar reports it.
 */
final readonly class VoucherInfo
{
    /**
     * @param  list<array{code: int, message: string}>  $observations
     */
    public function __construct(
        public int $number,
        public int $documentType,
        public string $documentNumber,
        public string $date,
        public string $total,
        public ?string $cae,
        public ?string $caeExpiresOn,
        public string $result,
        public array $observations = [],
    ) {}
}
