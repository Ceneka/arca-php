<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Enums\ReceptorVatCondition;
use Ceneka\Arca\Padron\Taxpayer;
use Ceneka\Arca\Padron\TaxpayerMapper;
use PHPUnit\Framework\TestCase;

/**
 * The shapes getPersona_v2 returns, decoded the way SoapPadronGateway
 * decodes them (JSON round trip, so single items may come as objects).
 */
final class TaxpayerMapperTest extends TestCase
{
    private TaxpayerMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new TaxpayerMapper();
    }

    public function test_a_company_with_iva_in_the_general_regime(): void
    {
        $taxpayer = $this->map(<<<'JSON'
        {"personaReturn": {
            "datosGenerales": {
                "domicilioFiscal": {"direccion": "AV CORRIENTES 1234", "localidad": "CABA", "codPostal": "1043", "descripcionProvincia": "CAPITAL FEDERAL", "idProvincia": 0, "tipoDomicilio": "FISCAL"},
                "esSucesion": "N", "estadoClave": "ACTIVO", "idPersona": 30500010912,
                "razonSocial": "DISTRIBUIDORA DEL SUR S.A.", "tipoClave": "CUIT", "tipoPersona": "JURIDICA"
            },
            "datosRegimenGeneral": {
                "impuesto": [
                    {"descripcionImpuesto": "IVA", "estadoImpuesto": "ACTIVO", "idImpuesto": 30, "periodo": 202601},
                    {"descripcionImpuesto": "GANANCIAS SOCIEDADES", "estadoImpuesto": "ACTIVO", "idImpuesto": 20, "periodo": 202601}
                ],
                "regimen": [{"descripcionRegimen": "REGIMEN GENERAL", "idImpuesto": 30, "idRegimen": 1}]
            },
            "metadata": {"fechaHora": "2026-11-30T10:00:00-03:00", "servidor": "ws-padron-h"}
        }}
        JSON, '30500010912');

        $this->assertSame('30500010912', $taxpayer->cuit);
        $this->assertSame('JURIDICA', $taxpayer->personType);
        $this->assertSame('DISTRIBUIDORA DEL SUR S.A.', $taxpayer->name);
        $this->assertSame('AV CORRIENTES 1234, CABA, 1043, CAPITAL FEDERAL', $taxpayer->address);
        $this->assertSame('ACTIVO', $taxpayer->keyStatus);
        $this->assertSame(ReceptorVatCondition::ResponsableInscripto, $taxpayer->vatCondition);
        $this->assertNull($taxpayer->monotributoCategory);
        $this->assertSame([], $taxpayer->constanciaErrors);
        $this->assertSame(['id' => 1, 'label' => 'IVA Responsable Inscripto'], $taxpayer->toArray()['vat_condition']);
    }

    public function test_a_monotributista_with_a_single_tax_object(): void
    {
        $taxpayer = $this->map(<<<'JSON'
        {"personaReturn": {
            "datosGenerales": {"apellido": "PEREZ", "nombre": "JUAN CARLOS", "estadoClave": "ACTIVO", "tipoPersona": "FISICA",
                "domicilioFiscal": {"direccion": "CALLE FALSA 123", "localidad": "CORDOBA", "codPostal": "5000", "descripcionProvincia": "CORDOBA"}},
            "datosMonotributo": {
                "actividadMonotributista": {"idActividad": 620100, "descripcionActividad": "DESARROLLO Y PROGRAMACION"},
                "categoriaMonotributo": {"idCategoria": 3, "descripcionCategoria": "C", "idImpuesto": 20},
                "impuesto": {"idImpuesto": 20, "descripcionImpuesto": "MONOTRIBUTO", "estadoImpuesto": "ACTIVO"}
            }
        }}
        JSON, '20123456786');

        $this->assertSame('FISICA', $taxpayer->personType);
        $this->assertSame('PEREZ, JUAN CARLOS', $taxpayer->name);
        $this->assertSame(ReceptorVatCondition::Monotributo, $taxpayer->vatCondition);
        $this->assertSame('C', $taxpayer->monotributoCategory);
    }

    public function test_a_person_without_iva_is_consumidor_final_even_with_other_taxes(): void
    {
        $taxpayer = $this->map(<<<'JSON'
        {"personaReturn": {
            "datosGenerales": {"apellido": "GOMEZ", "nombre": "LUCIA", "tipoPersona": "FISICA", "estadoClave": "ACTIVO"},
            "datosRegimenGeneral": {"impuesto": {"idImpuesto": 103, "descripcionImpuesto": "SEGURIDAD SOCIAL", "estadoImpuesto": "ACTIVO"}}
        }}
        JSON, '20301112220');

        $this->assertSame('GOMEZ, LUCIA', $taxpayer->name);
        $this->assertNull($taxpayer->address);
        $this->assertSame(ReceptorVatCondition::ConsumidorFinal, $taxpayer->vatCondition);
    }

    public function test_iva_exempt_and_not_taxed_map_to_their_classes(): void
    {
        $exempt = $this->map($this->regimen(32), '33693450239');
        $notTaxed = $this->map($this->regimen(34), '33693450239');

        $this->assertSame(ReceptorVatCondition::Exento, $exempt->vatCondition);
        $this->assertSame(ReceptorVatCondition::NoAlcanzado, $notTaxed->vatCondition);
    }

    public function test_monotributo_wins_over_the_general_regime(): void
    {
        $vat = $this->mapper->vatCondition([
            'datosMonotributo' => ['impuesto' => [['idImpuesto' => 20]]],
            'datosRegimenGeneral' => ['impuesto' => [['idImpuesto' => 30]]],
        ]);

        $this->assertSame(ReceptorVatCondition::Monotributo, $vat);
    }

    public function test_no_registrations_at_all_is_consumidor_final(): void
    {
        $this->assertSame(ReceptorVatCondition::ConsumidorFinal, $this->mapper->vatCondition([]));
    }

    public function test_a_company_is_named_by_its_business_name(): void
    {
        $taxpayer = $this->map('{"personaReturn": {"datosGenerales": {"razonSocial": "CONSORCIO EDIFICIO LIBERTAD", "tipoPersona": "JURIDICA"}}}', '30711111115');

        $this->assertSame('CONSORCIO EDIFICIO LIBERTAD', $taxpayer->name);
        $this->assertSame(ReceptorVatCondition::ConsumidorFinal, $taxpayer->vatCondition);
    }

    public function test_constancia_errors_are_kept_for_a_partial_answer(): void
    {
        $taxpayer = $this->map(<<<'JSON'
        {"personaReturn": {
            "datosGenerales": {"apellido": "GOMEZ", "nombre": "LUCIA", "tipoPersona": "FISICA"},
            "errorConstancia": {"apellido": "GOMEZ", "nombre": "LUCIA", "idPersona": 20301112220, "error": ["No posee domicilio fiscal", "Sin actividad registrada"]}
        }}
        JSON, '20301112220');

        $this->assertSame(['No posee domicilio fiscal', 'Sin actividad registrada'], $taxpayer->constanciaErrors);
        $this->assertSame(['id' => 5, 'label' => 'Consumidor Final'], $taxpayer->toArray()['vat_condition']);

        $single = $this->map('{"personaReturn": {"datosGenerales": {"tipoPersona": "FISICA", "apellido": "X"}, "errorConstancia": {"error": "Dato incompleto"}}}', '20301112220');

        $this->assertSame(['Dato incompleto'], $single->constanciaErrors);
    }

    public function test_no_general_data_means_no_such_taxpayer(): void
    {
        $result = $this->mapper->fromPersonaReturn(
            json_decode('{"errorConstancia": {"error": ["No existe persona con ese Id"], "idPersona": 30712345671}}', true),
            '30712345671',
        );

        $this->assertNull($result);
    }

    public function test_a_constancia_refused_for_pending_registrations_is_a_partial_taxpayer(): void
    {
        $taxpayer = $this->map(<<<'JSON'
        {"personaReturn": {
            "errorConstancia": {
                "error": [
                    "La CUIT registra pendiente la constitución del domicilio fiscal electrónico de acuerdo a lo normado en la RG 4280/18 AFIP.",
                    "La CUIT registra una o más actividades económicas que no pertenecen al nomenclador de actividades vigente F. 883 RG AFIP3587/13"
                ],
                "idPersona": 30500010912
            },
            "metadata": {"fechaHora": "2026-11-30T23:55:21.120-03:00", "servidor": "setiwsh2"}
        }}
        JSON, '30500010912');

        $this->assertNotNull($taxpayer);
        $this->assertSame('30500010912', $taxpayer->cuit);
        $this->assertSame('JURIDICA', $taxpayer->personType);
        $this->assertNull($taxpayer->name);
        $this->assertNull($taxpayer->address);
        $this->assertNull($taxpayer->keyStatus);
        $this->assertNull($taxpayer->vatCondition);
        $this->assertCount(2, $taxpayer->constanciaErrors);
        $this->assertSame(['ws_sr_constancia_inscripcion'], $taxpayer->source);

        $array = $taxpayer->toArray();
        $this->assertNull($array['vat_condition']);
        $this->assertNull($array['name']);
        $this->assertSame(['ws_sr_constancia_inscripcion'], $array['source']);
    }

    public function test_a_refused_constancia_keeps_the_names_it_gives(): void
    {
        $taxpayer = $this->map(<<<'JSON'
        {"personaReturn": {
            "errorConstancia": {"apellido": "GOMEZ", "nombre": "LUCIA", "error": "Sin domicilio fiscal electrónico", "idPersona": 20301112220}
        }}
        JSON, '20301112220');

        $this->assertSame('FISICA', $taxpayer->personType);
        $this->assertSame('GOMEZ, LUCIA', $taxpayer->name);
        $this->assertNull($taxpayer->address);
        $this->assertNull($taxpayer->vatCondition);
    }

    public function test_a_refused_constancia_without_names_takes_the_person_type_from_the_cuit(): void
    {
        $person = $this->map('{"personaReturn": {"errorConstancia": {"error": "Pendiente"}}}', '20123456786');
        $company = $this->map('{"personaReturn": {"errorConstancia": {"error": "Pendiente"}}}', '30500010912');

        $this->assertSame('FISICA', $person->personType);
        $this->assertSame('JURIDICA', $company->personType);
        $this->assertNull($company->name);
    }

    public function test_a_no_such_person_error_is_no_taxpayer_even_inside_error_constancia(): void
    {
        $this->assertNull($this->map('{"personaReturn": {"errorConstancia": {"idPersona": 30500010912, "error": "No existe persona con ese Id"}}}', '30500010912'));
    }

    public function test_the_persona_of_padron_a13_is_named_and_addressed_by_its_fiscal_domicile(): void
    {
        $persona = $this->mapper->fromPersona(json_decode(json_encode(json_decode(<<<'JSON'
        {
            "apellido": "GOMEZ", "nombre": "LUCIA", "estadoClave": "ACTIVO", "tipoPersona": "FISICA", "idPersona": 20301112220,
            "domicilio": [
                {"direccion": "AV SIEMPREVIVA 742", "localidad": "ROSARIO", "codigoPostal": "2000", "descripcionProvincia": "SANTA FE", "tipoDomicilio": "LEGAL/REAL"},
                {"direccion": "CALLE FALSA 123", "localidad": "CORDOBA", "codigoPostal": "5000", "descripcionProvincia": "CORDOBA", "tipoDomicilio": "FISCAL"}
            ]
        }
        JSON)), true), '20301112220');

        $this->assertSame('FISICA', $persona->personType);
        $this->assertSame('GOMEZ, LUCIA', $persona->name);
        $this->assertSame('CALLE FALSA 123, CORDOBA, 5000, CORDOBA', $persona->address);
        $this->assertSame('ACTIVO', $persona->keyStatus);
        $this->assertNull($persona->vatCondition);
        $this->assertSame(['ws_sr_padron_a13'], $persona->source);
    }

    public function test_a_persona_with_a_single_domicile_object_and_no_fiscal_one_uses_the_first(): void
    {
        $persona = $this->mapper->fromPersona([
            'razonSocial' => 'FUNDACION EDUCAR',
            'tipoPersona' => 'JURIDICA',
            'domicilio' => ['direccion' => 'SAN MARTIN 10', 'localidad' => 'MENDOZA', 'codigoPostal' => '5500', 'tipoDomicilio' => 'LEGAL/REAL'],
        ], '30500010912');

        $this->assertSame('FUNDACION EDUCAR', $persona->name);
        $this->assertSame('SAN MARTIN 10, MENDOZA, 5500', $persona->address);
    }

    public function test_a_persona_without_domicile_has_no_address(): void
    {
        $persona = $this->mapper->fromPersona(['apellido' => 'GOMEZ', 'nombre' => 'LUCIA', 'tipoPersona' => 'FISICA'], '20301112220');

        $this->assertNull($persona->address);
    }

    public function test_a_constancia_completed_by_a_persona_keeps_its_tax_registrations(): void
    {
        $constancia = $this->mapper->fromPersonaReturn(['errorConstancia' => ['error' => 'Pendiente']], '30500010912');
        $persona = new Taxpayer(
            cuit: '30500010912',
            personType: 'JURIDICA',
            name: 'DISTRIBUIDORA DEL SUR S.A.',
            address: 'AV CORRIENTES 1234',
            keyStatus: 'ACTIVO',
            vatCondition: null,
            monotributoCategory: null,
            source: ['ws_sr_padron_a13'],
        );

        $completed = $constancia->completedBy($persona);

        $this->assertSame('DISTRIBUIDORA DEL SUR S.A.', $completed->name);
        $this->assertSame('AV CORRIENTES 1234', $completed->address);
        $this->assertSame('ACTIVO', $completed->keyStatus);
        $this->assertNull($completed->vatCondition);
        $this->assertSame(['Pendiente'], $completed->constanciaErrors);
        $this->assertSame(['ws_sr_constancia_inscripcion', 'ws_sr_padron_a13'], $completed->source);
        $this->assertTrue($completed->isComplete());
    }

    private function regimen(int $idImpuesto): string
    {
        return json_encode(['personaReturn' => [
            'datosGenerales' => ['tipoPersona' => 'JURIDICA', 'razonSocial' => 'FUNDACION EDUCAR'],
            'datosRegimenGeneral' => ['impuesto' => [['idImpuesto' => $idImpuesto]]],
        ]]);
    }

    private function map(string $json, string $cuit): ?Taxpayer
    {
        // Same decoding as SoapPadronGateway: the SOAP response, JSON round trip, arrays.
        $decoded = json_decode(json_encode(json_decode($json)), true);

        return $this->mapper->fromPersonaReturn($decoded['personaReturn'], $cuit);
    }
}
