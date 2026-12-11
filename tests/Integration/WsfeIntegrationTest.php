<?php

namespace Ceneka\Arca\Tests\Integration;

use Ceneka\Arca\ArcaClient;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Identity;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * WSFEv1 against ARCA's homologación environment.
 */
#[Group('integration')]
final class WsfeIntegrationTest extends IntegrationTestCase
{
    public function test_dummy_reports_the_wsfe_servers(): void
    {
        // FEDummy needs no certificate, so this test runs without credentials.
        $client = ArcaClient::create(new Identity('00000000000', '', '', Environment::Testing));

        $dummy = $client->dummy();

        $this->assertSame(['AppServer', 'DbServer', 'AuthServer'], array_keys($dummy));
        $this->assertNotSame('', $dummy['AppServer']);
    }

    public function test_last_authorized_answers_a_number(): void
    {
        $this->assertGreaterThanOrEqual(0, $this->client()->lastAuthorized($this->pointOfSale(), 11));
    }

    public function test_points_of_sale_are_listed(): void
    {
        $pointsOfSale = $this->client()->pointsOfSale();

        foreach ($pointsOfSale as $pointOfSale) {
            $this->assertArrayHasKey('number', $pointOfSale);
            $this->assertArrayHasKey('blocked', $pointOfSale);
        }
    }

    public function test_a_class_c_invoice_is_issued_and_consulted_when_enabled(): void
    {
        $this->requireCredentials();

        if (self::env('ARCA_TEST_ISSUE') !== '1') {
            $this->markTestSkipped('Set ARCA_TEST_ISSUE=1 to issue a real voucher in homologación.');
        }

        $client = $this->client();
        $pointOfSale = $this->pointOfSale();
        $number = $client->lastAuthorized($pointOfSale, 11) + 1;

        $result = $client->requestCae($pointOfSale, 11, [
            'Concepto' => 1,
            'DocTipo' => 99,
            'DocNro' => 0,
            'CbteDesde' => $number,
            'CbteHasta' => $number,
            'CbteFch' => (new DateTimeImmutable())->format('Ymd'),
            'ImpTotal' => 100.0,
            'ImpTotConc' => 0.0,
            'ImpNeto' => 100.0,
            'ImpOpEx' => 0.0,
            'ImpTrib' => 0.0,
            'ImpIVA' => 0.0,
            'MonId' => 'PES',
            'MonCotiz' => 1.0,
            'CondicionIVAReceptorId' => 5,
        ], ['test' => 'integration']);

        $this->assertTrue($result->isAuthorized(), $this->describe($result->errors, $result->observations));

        $voucher = $client->consult($pointOfSale, 11, $number);

        $this->assertNotNull($voucher);
        $this->assertSame($result->cae, $voucher->cae);
    }

    /**
     * @param  list<array{code: int, message: string}>  $errors
     * @param  list<array{code: int, message: string}>  $observations
     */
    private function describe(array $errors, array $observations): string
    {
        $messages = [];

        foreach ([...$errors, ...$observations] as $message) {
            $messages[] = "[{$message['code']}] {$message['message']}";
        }

        return $messages === [] ? 'ARCA did not authorize the voucher.' : implode(' ', $messages);
    }
}
