<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\CallContext;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Recording\InMemoryCallRecorder;
use Ceneka\Arca\Soap\SoapClientFactory;
use Ceneka\Arca\Soap\SoapWsfeGateway;
use Ceneka\Arca\Tests\Support\CannedSoapClient;
use Ceneka\Arca\Tests\Support\ThrowingCallRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoapClient;

/**
 * Runs the real SoapClient against the stored WSDL with canned ARCA answers,
 * to check the XML we send and how we read what comes back.
 */
final class SoapWsfeGatewayTest extends TestCase
{
    private CannedSoapClient $client;

    private InMemoryCallRecorder $recorder;

    private SoapWsfeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $options = new ArcaOptions();

        $this->client = new CannedSoapClient($options->wsdl('wsfe'), [
            'soap_version' => SOAP_1_2,
            'location' => Environment::Testing->wsfeUrl(),
            'features' => SOAP_SINGLE_ELEMENT_ARRAYS,
            'trace' => true,
            'exceptions' => true,
        ]);

        $factory = new class ($this->client) extends SoapClientFactory {
            public function __construct(private readonly SoapClient $client) {}

            public function make(string $service, Environment $environment): SoapClient
            {
                return $this->client;
            }
        };

        $this->recorder = new InMemoryCallRecorder();
        $this->gateway = new SoapWsfeGateway($factory, $this->recorder, $options);
    }

    public function test_it_sends_a_voucher_and_reads_the_cae(): void
    {
        $this->client->answer(<<<'XML'
            <FECAESolicitarResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECAESolicitarResult>
                <FeCabResp><Cuit>30712345671</Cuit><PtoVta>3</PtoVta><CbteTipo>11</CbteTipo><FchProceso>20261126120000</FchProceso><CantReg>1</CantReg><Resultado>A</Resultado><Reproceso>N</Reproceso></FeCabResp>
                <FeDetResp><FECAEDetResponse>
                    <Concepto>2</Concepto><DocTipo>86</DocTipo><DocNro>20123456786</DocNro><CbteDesde>7</CbteDesde><CbteHasta>7</CbteHasta><CbteFch>20261126</CbteFch><Resultado>A</Resultado>
                    <Observaciones><Obs><Code>10217</Code><Msg>Observacion de prueba</Msg></Obs></Observaciones>
                    <CAE>76470123456789</CAE><CAEFchVto>20261206</CAEFchVto>
                </FECAEDetResponse></FeDetResp>
            </FECAESolicitarResult></FECAESolicitarResponse>
            XML);

        $result = $this->gateway->requestCae($this->context(), $this->credentials(), 3, 11, [
            'Concepto' => 2, 'DocTipo' => 86, 'DocNro' => 20123456786, 'CbteDesde' => 7, 'CbteHasta' => 7,
            'CbteFch' => '20261126', 'ImpTotal' => 150000.0, 'ImpTotConc' => 0.0, 'ImpNeto' => 150000.0,
            'ImpOpEx' => 0.0, 'ImpTrib' => 0.0, 'ImpIVA' => 0.0, 'FchServDesde' => '20261101',
            'FchServHasta' => '20261130', 'FchVtoPago' => '20261210', 'MonId' => 'PES', 'MonCotiz' => 1.0,
            'CondicionIVAReceptorId' => 5,
            'CbtesAsoc' => ['CbteAsoc' => [['Tipo' => 11, 'PtoVta' => 3, 'Nro' => 6, 'Cuit' => '30712345671', 'CbteFch' => '20261101']]],
            'Opcionales' => ['Opcional' => [['Id' => '10', 'Valor' => '1'], ['Id' => '1011', 'Valor' => '86']]],
        ]);

        $this->assertTrue($result->isAuthorized());
        $this->assertSame('76470123456789', $result->cae);
        $this->assertSame('2026-12-06', $result->caeExpiresOn);
        $this->assertSame([['code' => 10217, 'message' => 'Observacion de prueba']], $result->observations);

        $request = $this->client->lastRequest;
        $this->assertStringContainsString('<ns1:CondicionIVAReceptorId>5</ns1:CondicionIVAReceptorId>', $request);
        $this->assertStringContainsString('<ns1:CbteAsoc><ns1:Tipo>11</ns1:Tipo><ns1:PtoVta>3</ns1:PtoVta><ns1:Nro>6</ns1:Nro>', $request);
        $this->assertSame(2, substr_count($request, '<ns1:Opcional>'));
        $this->assertStringContainsString('<ns1:Cuit>30712345671</ns1:Cuit>', $request);

        $call = $this->recorder->last();
        $this->assertNotNull($call);
        $this->assertSame('wsfe', $call->service);
        $this->assertSame('FECAESolicitar', $call->operation);
        $this->assertSame('ok', $call->outcome);
        $this->assertStringContainsString('[redacted]', (string) $call->request);
        $this->assertStringNotContainsString('the-token', (string) $call->request);
    }

    public function test_request_level_errors_are_returned_as_a_rejection(): void
    {
        $this->client->answer(<<<'XML'
            <FECAESolicitarResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECAESolicitarResult>
                <FeCabResp><Cuit>30712345671</Cuit><PtoVta>3</PtoVta><CbteTipo>11</CbteTipo><FchProceso>20261126120000</FchProceso><CantReg>1</CantReg><Resultado>R</Resultado><Reproceso>N</Reproceso></FeCabResp>
                <Errors><Err><Code>10016</Code><Msg>El numero o fecha del comprobante no se corresponde con el proximo a autorizar.</Msg></Err></Errors>
            </FECAESolicitarResult></FECAESolicitarResponse>
            XML);

        $result = $this->gateway->requestCae($this->context(), $this->credentials(), 3, 11, [
            'Concepto' => 1, 'DocTipo' => 99, 'DocNro' => 0, 'CbteDesde' => 9, 'CbteHasta' => 9, 'CbteFch' => '20261126',
            'ImpTotal' => 1.0, 'ImpTotConc' => 0.0, 'ImpNeto' => 1.0, 'ImpOpEx' => 0.0, 'ImpTrib' => 0.0, 'ImpIVA' => 0.0,
            'MonId' => 'PES', 'MonCotiz' => 1.0, 'CondicionIVAReceptorId' => 5,
        ]);

        $this->assertFalse($result->isAuthorized());
        $this->assertTrue($result->isRetryable());
        $this->assertSame(10016, $result->errors[0]['code']);
    }

    public function test_it_reads_a_voucher_and_treats_602_as_not_found(): void
    {
        $this->client->answer(<<<'XML'
            <FECompConsultarResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECompConsultarResult>
                <ResultGet>
                    <Concepto>2</Concepto><DocTipo>86</DocTipo><DocNro>20123456786</DocNro><CbteDesde>7</CbteDesde><CbteHasta>7</CbteHasta><CbteFch>20261126</CbteFch>
                    <ImpTotal>150000</ImpTotal><ImpTotConc>0</ImpTotConc><ImpNeto>150000</ImpNeto><ImpOpEx>0</ImpOpEx><ImpTrib>0</ImpTrib><ImpIVA>0</ImpIVA>
                    <MonId>PES</MonId><MonCotiz>1</MonCotiz>
                    <Resultado>A</Resultado><CodAutorizacion>76470123456789</CodAutorizacion><EmisionTipo>CAE</EmisionTipo><FchVto>20261206</FchVto><FchProceso>20261126120000</FchProceso>
                    <PtoVta>3</PtoVta><CbteTipo>11</CbteTipo>
                </ResultGet>
            </FECompConsultarResult></FECompConsultarResponse>
            XML);

        $voucher = $this->gateway->consult($this->context(), $this->credentials(), 3, 11, 7);

        $this->assertNotNull($voucher);
        $this->assertSame(7, $voucher->number);
        $this->assertSame('150000.00', $voucher->total);
        $this->assertSame('2026-11-26', $voucher->date);
        $this->assertSame('76470123456789', $voucher->cae);

        $this->client->answer(<<<'XML'
            <FECompConsultarResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECompConsultarResult>
                <Errors><Err><Code>602</Code><Msg>No existen datos en nuestros registros para los parametros ingresados.</Msg></Err></Errors>
            </FECompConsultarResult></FECompConsultarResponse>
            XML);

        $this->assertNull($this->gateway->consult($this->context(), $this->credentials(), 3, 11, 8));
    }

    public function test_it_reads_the_last_authorized_number(): void
    {
        $this->client->answer(<<<'XML'
            <FECompUltimoAutorizadoResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECompUltimoAutorizadoResult>
                <PtoVta>3</PtoVta><CbteTipo>11</CbteTipo><CbteNro>41</CbteNro>
            </FECompUltimoAutorizadoResult></FECompUltimoAutorizadoResponse>
            XML);

        $this->assertSame(41, $this->gateway->lastAuthorized($this->context(), $this->credentials(), 3, 11));
    }

    public function test_it_reads_the_points_of_sale(): void
    {
        $this->client->answer(<<<'XML'
            <FEParamGetPtosVentaResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FEParamGetPtosVentaResult>
                <ResultGet>
                    <PtoVenta><Nro>3</Nro><EmisionTipo>CAE - Facturación Electrónica Exento WS</EmisionTipo><Bloqueado>N</Bloqueado><FchBaja>NULL</FchBaja></PtoVenta>
                    <PtoVenta><Nro>4</Nro><EmisionTipo>CAE - Facturación Electrónica</EmisionTipo><Bloqueado>S</Bloqueado><FchBaja>20260102</FchBaja></PtoVenta>
                </ResultGet>
            </FEParamGetPtosVentaResult></FEParamGetPtosVentaResponse>
            XML);

        $this->assertSame([
            ['number' => 3, 'emission_type' => 'CAE - Facturación Electrónica Exento WS', 'blocked' => false, 'deactivated_on' => null],
            ['number' => 4, 'emission_type' => 'CAE - Facturación Electrónica', 'blocked' => true, 'deactivated_on' => '2026-01-02'],
        ], $this->gateway->pointsOfSale($this->context(), $this->credentials()));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function incompleteCaeAnswers(): array
    {
        return [
            'no result' => [''],
            'empty result' => ['<FECAESolicitarResult/>'],
            'authorized without a CAE' => ['<FECAESolicitarResult><FeCabResp><Cuit>30712345671</Cuit><PtoVta>3</PtoVta><CbteTipo>11</CbteTipo><FchProceso>20261126120000</FchProceso><CantReg>1</CantReg><Resultado>A</Resultado><Reproceso>N</Reproceso></FeCabResp></FECAESolicitarResult>'],
        ];
    }

    #[DataProvider('incompleteCaeAnswers')]
    public function test_an_incomplete_cae_answer_is_a_transport_failure_not_a_rejection(string $result): void
    {
        $this->client->answer("<FECAESolicitarResponse xmlns=\"http://ar.gov.afip.dif.FEV1/\">{$result}</FECAESolicitarResponse>");

        $this->expectException(ArcaTransportException::class);

        $this->gateway->requestCae($this->context(), $this->credentials(), 3, 11, [
            'Concepto' => 1, 'DocTipo' => 99, 'DocNro' => 0, 'CbteDesde' => 9, 'CbteHasta' => 9, 'CbteFch' => '20261126',
            'ImpTotal' => 1.0, 'ImpTotConc' => 0.0, 'ImpNeto' => 1.0, 'ImpOpEx' => 0.0, 'ImpTrib' => 0.0, 'ImpIVA' => 0.0,
            'MonId' => 'PES', 'MonCotiz' => 1.0, 'CondicionIVAReceptorId' => 5,
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function incompleteVouchers(): array
    {
        return [
            'no result' => [''],
            'empty result' => ['<FECompConsultarResult/>'],
            'empty voucher' => ['<FECompConsultarResult><ResultGet/></FECompConsultarResult>'],
            'voucher without CAE or amounts' => ['<FECompConsultarResult><ResultGet><Concepto>2</Concepto><DocTipo>86</DocTipo><DocNro>20123456786</DocNro><CbteDesde>7</CbteDesde><CbteHasta>7</CbteHasta><CbteFch>20261126</CbteFch></ResultGet></FECompConsultarResult>'],
        ];
    }

    #[DataProvider('incompleteVouchers')]
    public function test_an_incomplete_voucher_is_a_transport_failure_not_a_different_voucher(string $result): void
    {
        $this->client->answer("<FECompConsultarResponse xmlns=\"http://ar.gov.afip.dif.FEV1/\">{$result}</FECompConsultarResponse>");

        $this->expectException(ArcaTransportException::class);

        $this->gateway->consult($this->context(), $this->credentials(), 3, 11, 7);
    }

    public function test_a_missing_last_number_is_not_read_as_zero(): void
    {
        $this->client->answer('<FECompUltimoAutorizadoResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECompUltimoAutorizadoResult/></FECompUltimoAutorizadoResponse>');

        $this->expectException(ArcaTransportException::class);

        $this->gateway->lastAuthorized($this->context(), $this->credentials(), 3, 11);
    }

    public function test_a_soap_fault_is_a_transport_failure(): void
    {
        $this->client->fault('HTTP', 'Could not connect to host');

        $this->expectException(ArcaTransportException::class);

        $this->gateway->lastAuthorized($this->context(), $this->credentials(), 3, 11);
    }

    public function test_a_broken_recorder_does_not_break_the_call(): void
    {
        $recorder = new ThrowingCallRecorder();
        $factory = new class ($this->client) extends SoapClientFactory {
            public function __construct(private readonly SoapClient $client) {}

            public function make(string $service, Environment $environment): SoapClient
            {
                return $this->client;
            }
        };
        $gateway = new SoapWsfeGateway($factory, $recorder, new ArcaOptions());

        $this->client->answer(<<<'XML'
            <FECompUltimoAutorizadoResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECompUltimoAutorizadoResult>
                <PtoVta>3</PtoVta><CbteTipo>11</CbteTipo><CbteNro>41</CbteNro>
            </FECompUltimoAutorizadoResult></FECompUltimoAutorizadoResponse>
            XML);

        $this->assertSame(41, $gateway->lastAuthorized($this->context(), $this->credentials(), 3, 11));
        $this->assertTrue($recorder->called);
    }

    public function test_the_default_factory_targets_the_official_host(): void
    {
        $factory = new SoapClientFactory(new ArcaOptions());

        $this->assertSame(Environment::Testing->wsfeUrl(), $factory->location('wsfe', Environment::Testing));
    }

    private function context(): CallContext
    {
        return new CallContext(Environment::Testing);
    }

    private function credentials(): Credentials
    {
        return new Credentials('the-token', 'the-sign', '30712345671');
    }
}
