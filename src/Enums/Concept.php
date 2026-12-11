<?php

namespace Ceneka\Arca\Enums;

/**
 * WSFEv1 Concepto.
 */
enum Concept: int
{
    case Products = 1;
    case Services = 2;
    case ProductsAndServices = 3;

    public function includesServices(): bool
    {
        return $this !== self::Products;
    }

    /**
     * Days CbteFch may sit before or after the request date.
     */
    public function dateToleranceDays(): int
    {
        return $this->includesServices() ? 10 : 5;
    }
}
