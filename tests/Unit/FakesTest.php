<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Enums\ReceptorVatCondition;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Padron\Taxpayer;
use Ceneka\Arca\Testing\FakePadron;
use Ceneka\Arca\Testing\FakeWsaa;
use Ceneka\Arca\Testing\FakeWsfe;
use Ceneka\Arca\Testing\TestCertificate;
use PHPUnit\Framework\TestCase;

final class FakesTest extends TestCase
{
    public function test_fake_wsfe_numbers_each_sequence_and_authorizes(): void
    {
        $wsfe = new FakeWsfe();

        $this->assertSame(0, $wsfe->lastAuthorized($this->context(), $this->credentials(), 3, 11));

        $result = $wsfe->requestCae($this->context(), $this->credentials(), 3, 11, $this->detail(1));

        $this->assertTrue($result->isAuthorized());
        $this->assertSame(1, $wsfe->lastAuthorized($this->context(), $this->credentials(), 3, 11));
        $this->assertNotNull($wsfe->consult($this->context(), $this->credentials(), 3, 11, 1));

        $this->assertTrue($wsfe->requestCae($this->context(), $this->credentials(), 3, 11, $this->detail(2))->isAuthorized());
        $this->assertCount(2, $wsfe->requests);
    }

    public function test_fake_wsfe_rejects_a_number_that_is_not_next(): void
    {
        $wsfe = new FakeWsfe();

        $result = $wsfe->requestCae($this->context(), $this->credentials(), 3, 11, $this->detail(9));

        $this->assertFalse($result->isAuthorized());
        $this->assertTrue($result->hasError(10016));
    }

    public function test_fake_wsfe_can_reject_a_voucher_with_an_observation(): void
    {
        $wsfe = new FakeWsfe();
        $wsfe->script(['reject', 10018, 'El campo CondicionIVAReceptorId es obligatorio.']);

        $result = $wsfe->requestCae($this->context(), $this->credentials(), 3, 11, $this->detail(1));

        $this->assertFalse($result->isAuthorized());
        $this->assertSame([['code' => 10018, 'message' => 'El campo CondicionIVAReceptorId es obligatorio.']], $result->observations);
    }

    public function test_fake_wsfe_can_fail_in_transit(): void
    {
        $wsfe = new FakeWsfe();
        $wsfe->script('timeout');

        $this->expectException(ArcaTransportException::class);

        $wsfe->requestCae($this->context(), $this->credentials(), 3, 11, $this->detail(1));
    }

    public function test_fake_wsfe_can_authorize_then_lose_the_answer(): void
    {
        $wsfe = new FakeWsfe();
        $wsfe->script('authorize_then_timeout');

        try {
            $wsfe->requestCae($this->context(), $this->credentials(), 3, 11, $this->detail(1));
            $this->fail('The fake must throw after authorizing.');
        } catch (ArcaTransportException) {
            $this->assertNotNull($wsfe->consult($this->context(), $this->credentials(), 3, 11, 1));
        }
    }

    public function test_fake_wsfe_can_be_down(): void
    {
        $wsfe = new FakeWsfe();
        $wsfe->down = true;

        $this->expectException(ArcaTransportException::class);

        $wsfe->lastAuthorized($this->context(), $this->credentials(), 3, 11);
    }

    public function test_fake_wsfe_can_script_query_failures(): void
    {
        $wsfe = new FakeWsfe();
        $wsfe->scriptQuery('expired_token');

        try {
            $wsfe->lastAuthorized($this->context(), $this->credentials(), 3, 11);
            $this->fail('The scripted query must fail.');
        } catch (ArcaServiceException $e) {
            $this->assertTrue($e->hasCode(600));
        }

        $this->assertSame(0, $wsfe->lastAuthorized($this->context(), $this->credentials(), 3, 11));
    }

    public function test_fake_wsfe_can_issue_a_voucher_elsewhere(): void
    {
        $wsfe = new FakeWsfe();

        $number = $wsfe->issueElsewhere(3, 11);

        $this->assertSame(1, $number);
        $this->assertSame(1, $wsfe->lastAuthorized($this->context(), $this->credentials(), 3, 11));
        $this->assertNotNull($wsfe->consult($this->context(), $this->credentials(), 3, 11, 1));
    }

    public function test_fake_padron_answers_and_can_be_scripted(): void
    {
        $padron = new FakePadron();
        $taxpayer = new Taxpayer('30500010912', 'JURIDICA', 'DISTRIBUIDORA', 'AV CORRIENTES 1234', 'ACTIVO', ReceptorVatCondition::ResponsableInscripto, null);
        $padron->put($taxpayer);

        $this->assertSame($taxpayer, $padron->getPersona($this->context(), $this->credentials(), '30500010912'));
        $this->assertSame(['30500010912'], $padron->requests);

        $padron->script('not_found');
        $this->assertNull($padron->getPersona($this->context(), $this->credentials(), '30500010912'));

        $padron->scriptA13('timeout');
        $this->expectException(ArcaTransportException::class);
        $padron->getPersonaA13($this->context(), $this->credentials(), '30500010912');
    }

    public function test_fake_wsaa_issues_tickets_and_can_be_scripted(): void
    {
        $wsaa = new FakeWsaa();

        $ticket = $wsaa->login($this->context(), 'certificate', 'private-key', 'wsfe');

        $this->assertSame('token-1', $ticket->token);
        $this->assertSame(1, $wsaa->logins);
        $this->assertTrue($ticket->isUsable(new \DateTimeImmutable(), 15));

        $wsaa->script('already_authenticated');

        try {
            $wsaa->login($this->context(), 'certificate', 'private-key', 'wsfe');
            $this->fail('The scripted login must fail.');
        } catch (ArcaAuthenticationException $e) {
            $this->assertTrue($e->isAlreadyAuthenticated());
        }

        $wsaa->script('not_authorized');
        $this->expectException(ArcaAuthenticationException::class);
        $wsaa->login($this->context(), 'certificate', 'private-key', 'wsfe');
    }

    public function test_test_certificate_is_cached_and_shaped_like_arcas(): void
    {
        $first = TestCertificate::for('30712345671');
        $second = TestCertificate::for('30712345671');

        $this->assertSame($first, $second);
        $this->assertSame(
            'CUIT 30712345671',
            openssl_x509_parse($first['certificate'])['subject']['serialNumber'] ?? null,
        );
    }

    private function context(): CallContext
    {
        return new CallContext(Environment::Testing);
    }

    private function credentials(): Credentials
    {
        return new Credentials('token', 'sign', '30712345671');
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(int $number): array
    {
        return [
            'Concepto' => 1,
            'DocTipo' => 99,
            'DocNro' => 0,
            'CbteDesde' => $number,
            'CbteHasta' => $number,
            'CbteFch' => '20261126',
            'ImpTotal' => 100.0,
            'ImpTotConc' => 0.0,
            'ImpNeto' => 100.0,
            'ImpOpEx' => 0.0,
            'ImpTrib' => 0.0,
            'ImpIVA' => 0.0,
            'MonId' => 'PES',
            'MonCotiz' => 1.0,
            'CondicionIVAReceptorId' => 5,
        ];
    }
}
