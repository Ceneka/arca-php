<?php

namespace Ceneka\Arca;

/**
 * Who is calling: an ARCA taxpayer (CUIT) with its own certificate and private
 * key, in one environment.
 *
 * The key identifies the identity in the {@see Tickets\TicketStore} and in the
 * locks that serialize ticket renewal. It defaults to "{environment}:{cuit}",
 * which is unique per CUIT; a host application that keeps several issuers per
 * CUIT (or wants a stable id across certificate rotations) can pass its own,
 * for example the issuer id from its database.
 */
final readonly class Identity
{
    public string $key;

    public function __construct(
        public string $cuit,
        public string $certificate,
        public string $privateKey,
        public Environment $environment,
        ?string $key = null,
    ) {
        $this->key = $key ?? "{$environment->value}:{$cuit}";
    }

    public function hasCredentials(): bool
    {
        return trim($this->certificate) !== '' && trim($this->privateKey) !== '';
    }
}
