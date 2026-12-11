<?php

namespace Ceneka\Arca;

/**
 * A WSAA access ticket ready to be sent as Auth to WSFEv1 or the padrón.
 */
final readonly class Credentials
{
    public function __construct(
        public string $token,
        public string $sign,
        public string $cuit,
    ) {}

    /**
     * @return array{Token: string, Sign: string, Cuit: string}
     */
    public function toAuth(): array
    {
        return ['Token' => $this->token, 'Sign' => $this->sign, 'Cuit' => $this->cuit];
    }
}
