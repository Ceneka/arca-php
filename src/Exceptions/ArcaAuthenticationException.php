<?php

namespace Ceneka\Arca\Exceptions;

/**
 * WSAA refused to issue an access ticket (bad certificate, service not
 * delegated, clock skew, or a ticket that already exists elsewhere).
 */
class ArcaAuthenticationException extends ArcaException
{
    public function __construct(string $message, public readonly ?string $faultCode = null)
    {
        parent::__construct($message);
    }

    /**
     * WSAA refuses a new ticket shortly after issuing one; the ticket it
     * complains about is still valid and can be reused.
     */
    public function isAlreadyAuthenticated(): bool
    {
        return str_contains((string) $this->faultCode, 'alreadyAuthenticated')
            || str_contains($this->getMessage(), 'ya posee un TA valido');
    }
}
