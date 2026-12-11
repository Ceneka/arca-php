<?php

namespace Ceneka\Arca\Recording;

/**
 * One SOAP exchange, with the credentials already redacted by
 * {@see \Ceneka\Arca\Soap\Redactor}.
 */
final readonly class CallRecord
{
    public const OUTCOME_OK = 'ok';
    public const OUTCOME_FAULT = 'fault';
    public const OUTCOME_NOT_FOUND = 'not_found';

    public function __construct(
        public string $service,
        public string $operation,
        public string $outcome,
        public ?string $request = null,
        public ?string $response = null,
        public ?string $error = null,
        public int $durationMs = 0,
    ) {}
}
