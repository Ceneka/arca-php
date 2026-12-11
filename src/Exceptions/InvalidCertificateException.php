<?php

namespace Ceneka\Arca\Exceptions;

/**
 * A certificate, private key or CSR cannot be used. The field names the input
 * a host application should report the error against ("certificate",
 * "private_key" or "csr").
 */
class InvalidCertificateException extends ArcaException
{
    public function __construct(string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
