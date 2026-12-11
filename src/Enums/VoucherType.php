<?php

namespace Ceneka\Arca\Enums;

/**
 * The kind of voucher, mapped to WSFEv1's CbteTipo for a letter.
 *
 * The Spanish labels and the invoice/note distinction used by printed
 * documents and payload validation stay in the host application.
 */
enum VoucherType: string
{
    case Invoice = 'invoice';
    case DebitNote = 'debit_note';
    case CreditNote = 'credit_note';

    /**
     * WSFEv1 CbteTipo for this kind and letter.
     */
    public function voucherType(Letter $letter): int
    {
        return match ($letter) {
            Letter::A => match ($this) {
                self::Invoice => 1,
                self::DebitNote => 2,
                self::CreditNote => 3,
            },
            Letter::B => match ($this) {
                self::Invoice => 6,
                self::DebitNote => 7,
                self::CreditNote => 8,
            },
            Letter::C => match ($this) {
                self::Invoice => 11,
                self::DebitNote => 12,
                self::CreditNote => 13,
            },
        };
    }

    /**
     * @return array{self, Letter}
     */
    public static function fromVoucherType(int $type): array
    {
        foreach (self::cases() as $kind) {
            foreach (Letter::cases() as $letter) {
                if ($kind->voucherType($letter) === $type) {
                    return [$kind, $letter];
                }
            }
        }

        throw new \ValueError("Unsupported voucher type {$type}.");
    }
}
