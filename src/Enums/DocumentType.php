<?php

namespace Ceneka\Arca\Enums;

/**
 * WSFEv1 DocTipo: how the receptor (or the issuer, in a few operations) is
 * identified.
 */
enum DocumentType: int
{
    case Cuit = 80;
    case Cuil = 86;
    case Cdi = 87;
    case Dni = 96;
    case ConsumidorFinal = 99;

    public function label(): string
    {
        return match ($this) {
            self::Cuit => 'CUIT',
            self::Cuil => 'CUIL',
            self::Cdi => 'CDI',
            self::Dni => 'DNI',
            self::ConsumidorFinal => 'Sin identificar',
        };
    }

    public function hasCheckDigit(): bool
    {
        return in_array($this, [self::Cuit, self::Cuil, self::Cdi], true);
    }
}
