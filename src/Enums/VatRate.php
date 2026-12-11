<?php

namespace Ceneka\Arca\Enums;

/**
 * Per-item VAT treatment on class A and B vouchers, with the AlicIva id
 * WSFEv1 expects. Class C items carry no VAT rate.
 */
enum VatRate: string
{
    case Exempt = 'exempt';
    case NotTaxed = 'not_taxed';
    case Zero = '0';
    case TwoAndHalf = '2.5';
    case Five = '5';
    case TenAndHalf = '10.5';
    case TwentyOne = '21';
    case TwentySeven = '27';

    public function isTaxed(): bool
    {
        return ! in_array($this, [self::Exempt, self::NotTaxed], true);
    }

    /**
     * Rate in basis points (21% = 2100).
     */
    public function basisPoints(): int
    {
        return match ($this) {
            self::Exempt, self::NotTaxed, self::Zero => 0,
            self::TwoAndHalf => 250,
            self::Five => 500,
            self::TenAndHalf => 1050,
            self::TwentyOne => 2100,
            self::TwentySeven => 2700,
        };
    }

    /**
     * AlicIva Id in WSFEv1.
     */
    public function arcaId(): ?int
    {
        return match ($this) {
            self::Exempt, self::NotTaxed => null,
            self::Zero => 3,
            self::TenAndHalf => 4,
            self::TwentyOne => 5,
            self::TwentySeven => 6,
            self::Five => 8,
            self::TwoAndHalf => 9,
        };
    }
}
