<?php

namespace Ceneka\Arca\Padron;

use Ceneka\Arca\Enums\ReceptorVatCondition;

/**
 * Turns the decoded personaReturn of getPersona_v2 into a Taxpayer.
 *
 * Repeated elements arrive as a list, or as a single object when the SOAP
 * client does not wrap single items; both shapes are accepted.
 */
class TaxpayerMapper
{
    private const MONOTRIBUTO_TAX = 20;

    private const IVA_TAX = 30;

    private const IVA_EXEMPT_TAX = 32;

    private const IVA_NOT_TAXED_TAX = 34;

    /**
     * A constancia with datosGenerales is the full answer. Without it, an
     * errorConstancia means ARCA knows the CUIT but would not issue the
     * constancia: what it still names is kept, the rest is null. Neither
     * means there is no such taxpayer.
     *
     * @param  array<string, mixed>  $personaReturn
     */
    public function fromPersonaReturn(array $personaReturn, string $cuit): ?Taxpayer
    {
        $general = $personaReturn['datosGenerales'] ?? null;

        if (is_array($general)) {
            $personType = $this->personType($general, $cuit);

            return new Taxpayer(
                cuit: $cuit,
                personType: $personType,
                name: $this->name($general, $personType),
                address: $this->address($general['domicilioFiscal'] ?? null),
                keyStatus: $this->string($general['estadoClave'] ?? null),
                vatCondition: $this->vatCondition($personaReturn),
                monotributoCategory: $this->monotributoCategory($personaReturn),
                constanciaErrors: $this->constanciaErrors($personaReturn['errorConstancia'] ?? null),
            );
        }

        $errorConstancia = $personaReturn['errorConstancia'] ?? null;

        if (! is_array($errorConstancia)) {
            return null;
        }

        $errors = $this->constanciaErrors($errorConstancia);

        if ($this->saysNoSuchPerson($errors)) {
            return null;
        }

        $person = [
            'tipoPersona' => $errorConstancia['tipoPersona'] ?? null,
            'apellido' => $errorConstancia['apellido'] ?? null,
            'nombre' => $errorConstancia['nombre'] ?? null,
            'razonSocial' => $errorConstancia['razonSocial'] ?? null,
        ];
        $personType = $this->personType($person, $cuit);

        return new Taxpayer(
            cuit: $cuit,
            personType: $personType,
            name: $this->name($person, $personType) ?: null,
            address: null,
            keyStatus: null,
            vatCondition: null,
            monotributoCategory: null,
            constanciaErrors: $errors,
        );
    }

    /**
     * The persona of ws_sr_padron_a13 (getPersona → personaReturn.persona):
     * the name, the fiscal address and the key status. It carries no tax
     * registrations, so the IVA condition stays null.
     *
     * @param  array<string, mixed>  $persona
     */
    public function fromPersona(array $persona, string $cuit): ?Taxpayer
    {
        $personType = $this->personType($persona, $cuit);

        return new Taxpayer(
            cuit: $cuit,
            personType: $personType,
            name: $this->name($persona, $personType) ?: null,
            address: $this->address($this->fiscalDomicile($persona['domicilio'] ?? null)),
            keyStatus: $this->string($persona['estadoClave'] ?? null),
            vatCondition: null,
            monotributoCategory: null,
            source: [Taxpayer::PADRON_A13],
        );
    }

    /**
     * @param  list<string>  $errors
     */
    private function saysNoSuchPerson(array $errors): bool
    {
        foreach ($errors as $error) {
            if (preg_match('/no existe persona/iu', $error)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $personaReturn
     */
    private function monotributoCategory(array $personaReturn): ?string
    {
        $category = $personaReturn['datosMonotributo']['categoriaMonotributo']['descripcionCategoria'] ?? null;

        return $this->string($category);
    }

    /**
     * The FISCAL domicile, else the first one listed.
     */
    private function fiscalDomicile(mixed $domiciles): mixed
    {
        $items = array_values(array_filter($this->items($domiciles), 'is_array'));

        foreach ($items as $domicile) {
            if (strtoupper((string) ($domicile['tipoDomicilio'] ?? '')) === 'FISCAL') {
                return $domicile;
            }
        }

        return $items[0] ?? null;
    }

    /**
     * Map the tax registrations to WSFE's CondicionIVAReceptorId: Monotributo
     * first, then the IVA status in the general regime, and anyone else is a
     * final consumer.
     *
     * @param  array<string, mixed>  $personaReturn
     */
    public function vatCondition(array $personaReturn): ReceptorVatCondition
    {
        $monotributoTaxes = $this->items($personaReturn['datosMonotributo']['impuesto'] ?? null);
        $regimenTaxes = $this->items($personaReturn['datosRegimenGeneral']['impuesto'] ?? null);

        if ($this->hasTax($monotributoTaxes, self::MONOTRIBUTO_TAX)) {
            return ReceptorVatCondition::Monotributo;
        }

        return match (true) {
            $this->hasTax($regimenTaxes, self::IVA_TAX) => ReceptorVatCondition::ResponsableInscripto,
            $this->hasTax($regimenTaxes, self::IVA_EXEMPT_TAX) => ReceptorVatCondition::Exento,
            $this->hasTax($regimenTaxes, self::IVA_NOT_TAXED_TAX) => ReceptorVatCondition::NoAlcanzado,
            default => ReceptorVatCondition::ConsumidorFinal,
        };
    }

    /**
     * As declared; else by the surname; else by the CUIT's prefix (20, 23, 24
     * and 27 are persons, the rest companies).
     *
     * @param  array<string, mixed>  $general
     */
    private function personType(array $general, string $cuit): string
    {
        $declared = strtoupper((string) ($general['tipoPersona'] ?? ''));

        if (in_array($declared, ['FISICA', 'JURIDICA'], true)) {
            return $declared;
        }

        if ($this->string($general['apellido'] ?? null) !== null) {
            return 'FISICA';
        }

        return in_array(substr($cuit, 0, 2), ['20', '23', '24', '27'], true) ? 'FISICA' : 'JURIDICA';
    }

    /**
     * "APELLIDO, NOMBRE" for persons, the business name for companies; each
     * falls back to the other when ARCA left it empty.
     *
     * @param  array<string, mixed>  $general
     */
    private function name(array $general, string $personType): string
    {
        $person = implode(', ', array_filter([
            $this->string($general['apellido'] ?? null),
            $this->string($general['nombre'] ?? null),
        ]));

        $company = $this->string($general['razonSocial'] ?? null) ?? '';

        return $personType === 'FISICA'
            ? ($person !== '' ? $person : $company)
            : ($company !== '' ? $company : $person);
    }

    private function address(mixed $domicile): ?string
    {
        if (! is_array($domicile)) {
            return null;
        }

        // The constancia spells the postal code codPostal, the a13 persona codigoPostal.
        $parts = array_filter([
            $this->string($domicile['direccion'] ?? null),
            $this->string($domicile['localidad'] ?? null),
            $this->string($domicile['codPostal'] ?? $domicile['codigoPostal'] ?? null),
            $this->string($domicile['descripcionProvincia'] ?? null),
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * @return list<string>
     */
    private function constanciaErrors(mixed $errorConstancia): array
    {
        if (! is_array($errorConstancia)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (mixed $error): ?string => $this->string($error),
            $this->items($errorConstancia['error'] ?? null),
        )));
    }

    /**
     * @param  list<mixed>  $taxes
     */
    private function hasTax(array $taxes, int $id): bool
    {
        foreach ($taxes as $tax) {
            if (is_array($tax) && (int) ($tax['idImpuesto'] ?? 0) === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * A repeated element as a list: a single object becomes a one-item list.
     *
     * @return list<mixed>
     */
    private function items(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (! is_array($value)) {
            return [$value];
        }

        return array_is_list($value) ? $value : [$value];
    }

    private function string(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
