<?php

namespace Ceneka\Arca\Enums;

/**
 * The voucher class. Class A and B discriminate VAT; class C has no VAT
 * breakdown, so the whole amount goes to ImpNeto.
 */
enum Letter: string
{
    case A = 'A';
    case B = 'B';
    case C = 'C';

    public function discriminatesVat(): bool
    {
        return $this !== self::C;
    }
}
