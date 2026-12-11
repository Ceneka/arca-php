<?php

namespace Ceneka\Arca\Padron;

use Ceneka\Arca\Enums\ReceptorVatCondition;

/**
 * A taxpayer as ARCA's padrón describes it, reduced to what a voucher needs:
 * who it is, where, and how it is taxed.
 *
 * The constancia (ws_sr_constancia_inscripcion) may refuse to issue the
 * constancia while registrations are pending; the person is still there, so
 * the fields it could not give are null and constanciaErrors says why. A null
 * vatCondition means the caller must pick it.
 */
final readonly class Taxpayer
{
    public const CONSTANCIA = 'ws_sr_constancia_inscripcion';

    public const PADRON_A13 = 'ws_sr_padron_a13';

    /**
     * @param  'FISICA'|'JURIDICA'  $personType
     * @param  list<string>  $constanciaErrors
     * @param  list<string>  $source  the services that contributed to this answer
     */
    public function __construct(
        public string $cuit,
        public string $personType,
        public ?string $name,
        public ?string $address,
        public ?string $keyStatus,
        public ?ReceptorVatCondition $vatCondition,
        public ?string $monotributoCategory,
        public array $constanciaErrors = [],
        public array $source = [self::CONSTANCIA],
    ) {}

    public function isComplete(): bool
    {
        return $this->name !== null && $this->address !== null;
    }

    /**
     * Fill what this answer lacks from a persona read with ws_sr_padron_a13.
     * The persona's person type and key status replace ours (the constancia
     * may only have guessed the person type); the tax registrations stay.
     */
    public function completedBy(self $persona): self
    {
        return new self(
            cuit: $this->cuit,
            personType: $persona->personType,
            name: $this->name ?? $persona->name,
            address: $this->address ?? $persona->address,
            keyStatus: $persona->keyStatus ?? $this->keyStatus,
            vatCondition: $this->vatCondition,
            monotributoCategory: $this->monotributoCategory,
            constanciaErrors: $this->constanciaErrors,
            source: array_values(array_unique([...$this->source, ...$persona->source])),
        );
    }

    /**
     * @return array{cuit: string, person_type: string, name: ?string, address: ?string, key_status: ?string, vat_condition: ?array{id: int, label: string}, monotributo_category: ?string, constancia_errors: list<string>, source: list<string>}
     */
    public function toArray(): array
    {
        return [
            'cuit' => $this->cuit,
            'person_type' => $this->personType,
            'name' => $this->name,
            'address' => $this->address,
            'key_status' => $this->keyStatus,
            'vat_condition' => $this->vatCondition === null ? null : [
                'id' => $this->vatCondition->value,
                'label' => $this->vatCondition->label(),
            ],
            'monotributo_category' => $this->monotributoCategory,
            'constancia_errors' => $this->constanciaErrors,
            'source' => $this->source,
        ];
    }
}
