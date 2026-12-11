<?php

namespace Ceneka\Arca\Wsfe;

/**
 * ARCA's answer to FECAESolicitar for a single voucher.
 */
final readonly class CaeResult
{
    /**
     * Request-level errors that mean ARCA did not process the request, so the
     * number was not used and the same voucher can be sent again later.
     *  500/501/502: internal application, database or token errors.
     *  600: the access ticket was rejected.
     *  10016: CbteDesde is not the next number (someone else used it).
     */
    private const RETRYABLE_ERRORS = [500, 501, 502, 600, 10016];

    /**
     * @param  list<array{code: int, message: string}>  $observations
     * @param  list<array{code: int, message: string}>  $errors
     * @param  list<array{code: int, message: string}>  $events
     */
    public function __construct(
        public string $result,
        public ?string $cae,
        public ?string $caeExpiresOn,
        public array $observations = [],
        public array $errors = [],
        public array $events = [],
    ) {}

    public function isAuthorized(): bool
    {
        return $this->result === 'A' && $this->cae !== null && $this->cae !== '';
    }

    public function hasError(int ...$codes): bool
    {
        foreach ($this->errors as $error) {
            if (in_array($error['code'], $codes, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the request was not processed, so sending the same voucher
     * again later would not duplicate it.
     */
    public function isRetryable(): bool
    {
        return ! $this->isAuthorized() && $this->hasError(...self::RETRYABLE_ERRORS);
    }
}
