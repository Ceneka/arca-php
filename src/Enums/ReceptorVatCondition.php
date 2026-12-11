<?php

namespace Ceneka\Arca\Enums;

/**
 * CondicionIVAReceptorId (RG 5616/2024), mandatory on every voucher from
 * 2026-12-01. Allowed classes follow the "Condición frente al IVA del
 * receptor" table of the WSFEv1 developer manual v4.8.
 */
enum ReceptorVatCondition: int
{
    case ResponsableInscripto = 1;
    case Exento = 4;
    case ConsumidorFinal = 5;
    case Monotributo = 6;
    case NoCategorizado = 7;
    case ProveedorExterior = 8;
    case ClienteExterior = 9;
    case Liberado = 10;
    case MonotributistaSocial = 13;
    case NoAlcanzado = 15;
    case MonotributoPromovido = 16;

    public function label(): string
    {
        return match ($this) {
            self::ResponsableInscripto => 'IVA Responsable Inscripto',
            self::Exento => 'IVA Sujeto Exento',
            self::ConsumidorFinal => 'Consumidor Final',
            self::Monotributo => 'Responsable Monotributo',
            self::NoCategorizado => 'Sujeto No Categorizado',
            self::ProveedorExterior => 'Proveedor del Exterior',
            self::ClienteExterior => 'Cliente del Exterior',
            self::Liberado => 'IVA Liberado – Ley N° 19.640',
            self::MonotributistaSocial => 'Monotributista Social',
            self::NoAlcanzado => 'IVA No Alcanzado',
            self::MonotributoPromovido => 'Monotributo Trabajador Independiente Promovido',
        };
    }

    public function acceptsLetter(Letter $letter): bool
    {
        return match ($letter) {
            Letter::A => in_array($this, [
                self::ResponsableInscripto,
                self::Monotributo,
                self::MonotributistaSocial,
                self::MonotributoPromovido,
            ], true),
            Letter::B => ! in_array($this, [
                self::ResponsableInscripto,
                self::Monotributo,
                self::MonotributistaSocial,
                self::MonotributoPromovido,
            ], true),
            Letter::C => true,
        };
    }
}
