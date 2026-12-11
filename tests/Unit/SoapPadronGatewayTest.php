<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\CallContext;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Enums\ReceptorVatCondition;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Padron\TaxpayerMapper;
use Ceneka\Arca\Recording\InMemoryCallRecorder;
use Ceneka\Arca\Soap\SoapClientFactory;
use Ceneka\Arca\Soap\SoapPadronGateway;
use Ceneka\Arca\Tests\Support\CannedSoapClient;
use PHPUnit\Framework\TestCase;
use SoapClient;

/**
 * Runs the real SoapClient against the stored padrón WSDLs (SOAP 1.1) with
 * canned answers: what we send, what we read back, and what faults mean.
 */
final class SoapPadronGatewayTest extends TestCase
{
    private CannedSoapClient $client;

    private CannedSoapClient $a13;

    private InMemoryCallRecorder $recorder;

    private SoapPadronGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $options = new ArcaOptions();

        $this->client = new CannedSoapClient($options->wsdl('padron'), [
            'soap_version' => SOAP_1_1,
            'location' => Environment::Testing->padronUrl(),
            'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
            'trace' => true,
            'exceptions' => true,
        ]);

        $this->a13 = new CannedSoapClient($options->wsdl('padron_a13'), [
            'soap_version' => SOAP_1_1,
            'location' => Environment::Testing->padronA13Url(),
            'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
            'trace' => true,
            'exceptions' => true,
        ]);

        $factory = new class ($this->client, $this->a13) extends SoapClientFactory {
            public function __construct(private readonly SoapClient $client, private readonly SoapClient $a13) {}

            public function make(string $service, Environment $environment): SoapClient
            {
                return $service === 'padron_a13' ? $this->a13 : $this->client;
            }
        };

        $this->recorder = new InMemoryCallRecorder();
        $this->gateway = new SoapPadronGateway($factory, $this->recorder, $options, new TaxpayerMapper());
    }

    public function test_it_sends_get_persona_v2_and_maps_the_answer(): void
    {
        $this->client->answer(<<<'XML'
            <getPersona_v2Response xmlns="http://a5.soap.ws.server.puc.sr/"><personaReturn>
                <datosGenerales>
                    <domicilioFiscal><direccion>AV CORRIENTES 1234</direccion><localidad>CABA</localidad><codPostal>1043</codPostal><descripcionProvincia>CAPITAL FEDERAL</descripcionProvincia><idProvincia>0</idProvincia><tipoDomicilio>FISCAL</tipoDomicilio></domicilioFiscal>
                    <estadoClave>ACTIVO</estadoClave><idPersona>30500010912</idPersona><razonSocial>DISTRIBUIDORA DEL SUR S.A.</razonSocial><tipoClave>CUIT</tipoClave><tipoPersona>JURIDICA</tipoPersona>
                </datosGenerales>
                <datosRegimenGeneral>
                    <impuesto><idImpuesto>30</idImpuesto><descripcionImpuesto>IVA</descripcionImpuesto><estadoImpuesto>ACTIVO</estadoImpuesto></impuesto>
                </datosRegimenGeneral>
                <metadata><fechaHora>2026-11-30T10:00:00-03:00</fechaHora><servidor>ws-padron-h</servidor></metadata>
            </personaReturn></getPersona_v2Response>
            XML);

        $taxpayer = $this->gateway->getPersona($this->context(), $this->credentials(), '30500010912');

        $request = $this->client->lastRequest;
        $this->assertStringContainsString('getPersona_v2>', $request);
        $this->assertStringContainsString('<cuitRepresentada>30712345671</cuitRepresentada>', $request);
        $this->assertStringContainsString('<idPersona>30500010912</idPersona>', $request);
        $this->assertStringContainsString('<token>token-secreto</token>', $request);

        $this->assertNotNull($taxpayer);
        $this->assertSame('DISTRIBUIDORA DEL SUR S.A.', $taxpayer->name);
        $this->assertSame('AV CORRIENTES 1234, CABA, 1043, CAPITAL FEDERAL', $taxpayer->address);
        $this->assertSame(ReceptorVatCondition::ResponsableInscripto, $taxpayer->vatCondition);

        $call = $this->recorder->last();
        $this->assertNotNull($call);
        $this->assertSame('padron', $call->service);
        $this->assertSame('getPersona_v2', $call->operation);
        $this->assertSame('ok', $call->outcome);
        $this->assertStringNotContainsString('token-secreto', (string) $call->request);
        $this->assertStringNotContainsString('sign-secreto', (string) $call->request);
        $this->assertStringContainsString('<token>[redacted]</token>', (string) $call->request);
        $this->assertStringContainsString('<sign>[redacted]</sign>', (string) $call->request);
    }

    public function test_a_constancia_refused_for_pending_registrations_is_answered_with_its_errors(): void
    {
        $this->client->answer(<<<'XML'
            <getPersona_v2Response xmlns="http://a5.soap.ws.server.puc.sr/"><personaReturn>
                <errorConstancia>
                    <error>La CUIT registra pendiente la constitución del domicilio fiscal electrónico de acuerdo a lo normado en la RG 4280/18 AFIP.</error>
                    <error>La CUIT registra una o más actividades económicas que no pertenecen al nomenclador de actividades vigente F. 883 RG AFIP3587/13</error>
                    <idPersona>30500010912</idPersona>
                </errorConstancia>
                <metadata><fechaHora>2026-11-30T23:55:21.120-03:00</fechaHora><servidor>setiwsh2</servidor></metadata>
            </personaReturn></getPersona_v2Response>
            XML);

        $taxpayer = $this->gateway->getPersona($this->context(), $this->credentials(), '30500010912');

        $this->assertNotNull($taxpayer);
        $this->assertSame('30500010912', $taxpayer->cuit);
        $this->assertNull($taxpayer->name);
        $this->assertNull($taxpayer->address);
        $this->assertNull($taxpayer->vatCondition);
        $this->assertCount(2, $taxpayer->constanciaErrors);
        $this->assertStringContainsString('RG 4280/18', $taxpayer->constanciaErrors[0]);
        $this->assertSame(['ws_sr_constancia_inscripcion'], $taxpayer->source);
    }

    public function test_a_not_found_fault_is_no_taxpayer(): void
    {
        $this->client->fault('soap:Server', 'No existe persona con ese Id');

        $this->assertNull($this->gateway->getPersona($this->context(), $this->credentials(), '30712345671'));

        $call = $this->recorder->last();
        $this->assertNotNull($call);
        $this->assertSame('not_found', $call->outcome);
    }

    public function test_get_persona_of_padron_a13_sends_the_wrapped_request_and_maps_the_persona(): void
    {
        $this->a13->answer(<<<'XML'
            <getPersonaResponse xmlns="http://a13.soap.ws.server.puc.sr/"><personaReturn>
                <metadata><fechaHora>2026-11-30T10:00:00-03:00</fechaHora><servidor>ws-padron-h</servidor></metadata>
                <persona>
                    <apellido>GOMEZ</apellido><nombre>LUCIA</nombre><estadoClave>ACTIVO</estadoClave>
                    <idPersona>20301112220</idPersona><tipoPersona>FISICA</tipoPersona><tipoClave>CUIT</tipoClave>
                    <domicilio><direccion>AV SIEMPREVIVA 742</direccion><localidad>ROSARIO</localidad><codigoPostal>2000</codigoPostal><descripcionProvincia>SANTA FE</descripcionProvincia><tipoDomicilio>LEGAL/REAL</tipoDomicilio></domicilio>
                    <domicilio><direccion>CALLE FALSA 123</direccion><localidad>CORDOBA</localidad><codigoPostal>5000</codigoPostal><descripcionProvincia>CORDOBA</descripcionProvincia><tipoDomicilio>FISCAL</tipoDomicilio></domicilio>
                </persona>
            </personaReturn></getPersonaResponse>
            XML);

        $persona = $this->gateway->getPersonaA13($this->context(), $this->credentials(), '20301112220');

        $request = $this->a13->lastRequest;
        $this->assertStringContainsString('getPersona>', $request);
        $this->assertStringNotContainsString('getPersona_v2', $request);
        $this->assertStringContainsString('<cuitRepresentada>30712345671</cuitRepresentada>', $request);
        $this->assertStringContainsString('<idPersona>20301112220</idPersona>', $request);
        $this->assertStringContainsString('<token>token-secreto</token>', $request);

        $this->assertNotNull($persona);
        $this->assertSame('FISICA', $persona->personType);
        $this->assertSame('GOMEZ, LUCIA', $persona->name);
        $this->assertSame('CALLE FALSA 123, CORDOBA, 5000, CORDOBA', $persona->address);
        $this->assertSame('ACTIVO', $persona->keyStatus);
        $this->assertNull($persona->vatCondition);
        $this->assertSame(['ws_sr_padron_a13'], $persona->source);

        $call = $this->recorder->last();
        $this->assertNotNull($call);
        $this->assertSame('padron_a13', $call->service);
        $this->assertSame('getPersona', $call->operation);
        $this->assertSame('ok', $call->outcome);
        $this->assertStringNotContainsString('token-secreto', (string) $call->request);
        $this->assertStringNotContainsString('sign-secreto', (string) $call->request);
        $this->assertStringContainsString('<token>[redacted]</token>', (string) $call->request);
    }

    public function test_get_persona_of_padron_a13_without_persona_is_no_taxpayer(): void
    {
        $this->a13->answer('<getPersonaResponse xmlns="http://a13.soap.ws.server.puc.sr/"><personaReturn><metadata><servidor>ws-padron-h</servidor></metadata></personaReturn></getPersonaResponse>');

        $this->assertNull($this->gateway->getPersonaA13($this->context(), $this->credentials(), '20301112220'));
    }

    public function test_a_padron_a13_not_authorized_fault_is_an_authentication_problem(): void
    {
        $this->a13->fault('soap:Server', 'El computador no está autorizado para acceder al servicio ws_sr_padron_a13.');

        $this->expectException(ArcaAuthenticationException::class);

        $this->gateway->getPersonaA13($this->context(), $this->credentials(), '20301112220');
    }

    public function test_an_answer_without_persona_return_is_no_taxpayer(): void
    {
        $this->client->answer('<getPersona_v2Response xmlns="http://a5.soap.ws.server.puc.sr/"/>');

        $this->assertNull($this->gateway->getPersona($this->context(), $this->credentials(), '30712345671'));
    }

    public function test_a_person_error_answer_is_no_taxpayer(): void
    {
        $this->client->answer(<<<'XML'
            <getPersona_v2Response xmlns="http://a5.soap.ws.server.puc.sr/"><personaReturn>
                <errorConstancia><idPersona>30712345671</idPersona><error>No existe persona con ese Id</error></errorConstancia>
            </personaReturn></getPersona_v2Response>
            XML);

        $this->assertNull($this->gateway->getPersona($this->context(), $this->credentials(), '30712345671'));
    }

    public function test_a_not_authorized_fault_is_an_authentication_problem(): void
    {
        $this->client->fault('soap:Server', 'El computador no está autorizado para acceder al servicio ws_sr_constancia_inscripcion.');

        $this->expectException(ArcaAuthenticationException::class);

        try {
            $this->gateway->getPersona($this->context(), $this->credentials(), '30500010912');
        } finally {
            $call = $this->recorder->last();
            $this->assertNotNull($call);
            $this->assertSame('fault', $call->outcome);
        }
    }

    public function test_a_rejected_ticket_fault_is_error_600_so_the_ticket_is_renewed(): void
    {
        $this->client->fault('soap:Server', 'Token no valido o expirado');

        try {
            $this->gateway->getPersona($this->context(), $this->credentials(), '30500010912');
            $this->fail('A rejected ticket must throw.');
        } catch (ArcaServiceException $e) {
            $this->assertTrue($e->hasCode(600));
        }
    }

    public function test_other_faults_are_transport_failures(): void
    {
        $this->client->fault('soap:Server', 'Internal error');

        $this->expectException(ArcaTransportException::class);

        $this->gateway->getPersona($this->context(), $this->credentials(), '30500010912');
    }

    private function context(): CallContext
    {
        return new CallContext(Environment::Testing);
    }

    private function credentials(): Credentials
    {
        return new Credentials('token-secreto', 'sign-secreto', '30712345671');
    }
}
