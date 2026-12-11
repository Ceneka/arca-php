<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\ArcaClient;
use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\Contracts\WsfeGateway;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Identity;
use Ceneka\Arca\Padron\Taxpayer;
use Ceneka\Arca\Testing\FakePadron;
use Ceneka\Arca\Testing\FakeWsaa;
use Ceneka\Arca\Testing\FakeWsfe;
use Ceneka\Arca\Tests\Support\ArrayCache;
use Ceneka\Arca\Tests\Support\RecordingWsfeGateway;
use Ceneka\Arca\Tickets\InMemoryTicketStore;
use Ceneka\Arca\Tickets\NullLock;
use Ceneka\Arca\Tickets\TicketManager;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;

final class ArcaClientTest extends TestCase
{
    private Identity $identity;

    private FakeWsfe $wsfe;

    private FakeWsaa $wsaa;

    private FakePadron $padron;

    private ArrayCache $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->identity = new Identity('30712345671', 'certificate', 'private-key', Environment::Testing, 'issuer-1');
        $this->wsfe = new FakeWsfe();
        $this->wsaa = new FakeWsaa();
        $this->padron = new FakePadron();
        $this->cache = new ArrayCache();
    }

    public function test_dummy_answers_the_wsfe_servers(): void
    {
        $this->assertSame(
            ['AppServer' => 'OK', 'DbServer' => 'OK', 'AuthServer' => 'OK'],
            $this->client()->dummy(),
        );
    }

    public function test_last_authorized_uses_the_first_voucher_number(): void
    {
        $this->assertSame(0, $this->client()->lastAuthorized(3, 11));

        $this->wsfe->issueElsewhere(3, 11);

        $this->assertSame(1, $this->client()->lastAuthorized(3, 11));
    }

    public function test_consult_returns_null_for_an_unknown_voucher(): void
    {
        $this->assertNull($this->client()->consult(3, 11, 7));
    }

    public function test_points_of_sale_are_returned(): void
    {
        $this->assertSame(3, $this->client()->pointsOfSale()[0]['number']);
    }

    public function test_request_cae_authorizes_a_voucher(): void
    {
        $result = $this->client()->requestCae(3, 11, $this->detail());

        $this->assertTrue($result->isAuthorized());
        $this->assertNotNull($result->cae);
        $this->assertCount(1, $this->wsfe->requests);
    }

    public function test_request_cae_retries_once_when_the_ticket_is_rejected(): void
    {
        $this->wsfe->script(['error', 600, 'Token expirado']);

        $result = $this->client()->requestCae(3, 11, $this->detail());

        $this->assertTrue($result->isAuthorized());
        $this->assertCount(2, $this->wsfe->requests);
        $this->assertSame(2, $this->wsaa->logins, 'The rejected ticket is dropped and a new one is requested.');
    }

    public function test_request_cae_does_not_retry_a_rejection_twice(): void
    {
        $this->wsfe->script(['error', 600, 'Token expirado'], ['error', 600, 'Token expirado']);

        $result = $this->client()->requestCae(3, 11, $this->detail());

        $this->assertTrue($result->hasError(600));
        $this->assertCount(2, $this->wsfe->requests);
        $this->assertSame(2, $this->wsaa->logins);
    }

    public function test_a_transport_failure_in_request_cae_is_not_retried(): void
    {
        $this->wsfe->script('timeout');

        try {
            $this->client()->requestCae(3, 11, $this->detail());
            $this->fail('A transport failure must propagate.');
        } catch (ArcaTransportException) {
            $this->assertCount(1, $this->wsfe->requests, 'FECAESolicitar is never resent blindly.');
        }
    }

    public function test_a_lost_answer_is_reconciled_with_consult(): void
    {
        $client = $this->client();
        $this->wsfe->script('authorize_then_timeout');

        try {
            $client->requestCae(3, 11, $this->detail());
            $this->fail('The lost answer must throw.');
        } catch (ArcaTransportException) {
            // ARCA authorized voucher 1; the caller only has to ask.
        }

        $voucher = $client->consult(3, 11, 1);

        $this->assertNotNull($voucher);
        $this->assertSame(1, $voucher->number);
        $this->assertNotNull($voucher->cae);
    }

    public function test_queries_retry_once_when_the_ticket_is_rejected(): void
    {
        $this->wsfe->scriptQuery('expired_token');

        $pointsOfSale = $this->client()->pointsOfSale();

        $this->assertSame(3, $pointsOfSale[0]['number']);
        $this->assertSame(2, $this->wsaa->logins);
    }

    public function test_queries_do_not_retry_a_rejected_ticket_twice(): void
    {
        $this->wsfe->scriptQuery('expired_token', 'expired_token');

        try {
            $this->client()->pointsOfSale();
            $this->fail('A rejected ticket must throw after the single retry.');
        } catch (ArcaServiceException $e) {
            $this->assertTrue($e->hasCode(600));
            $this->assertSame(2, $this->wsaa->logins);
        }
    }

    public function test_taxpayer_is_completed_by_padron_a13_and_cached(): void
    {
        $this->padron->put($this->incompleteConstancia());
        $this->padron->putPersona($this->persona());

        $client = $this->client($this->cache);
        $taxpayer = $client->taxpayer('30500010912');

        $this->assertNotNull($taxpayer);
        $this->assertSame('DISTRIBUIDORA DEL SUR S.A.', $taxpayer->name);
        $this->assertSame('AV CORRIENTES 1234', $taxpayer->address);
        $this->assertSame(['ws_sr_constancia_inscripcion', 'ws_sr_padron_a13'], $taxpayer->source);
        $this->assertSame(['30500010912'], $this->padron->requests);
        $this->assertSame(['30500010912'], $this->padron->requestsA13);

        $again = $client->taxpayer('30500010912');

        $this->assertSame($taxpayer, $again);
        $this->assertSame(['30500010912'], $this->padron->requests, 'The second lookup comes from the cache.');
        $this->assertSame(['30500010912'], $this->padron->requestsA13);

        $keys = $this->cache->keys();
        $this->assertCount(1, $keys);
        $this->assertMatchesRegularExpression('/^arca\.taxpayer\.[0-9a-f]{16}\.30500010912$/', $keys[0]);
    }

    public function test_a_failing_a13_answers_with_the_constancia_and_is_not_cached(): void
    {
        $this->padron->put($this->incompleteConstancia());
        $this->padron->scriptA13('timeout');

        $client = $this->client($this->cache);
        $taxpayer = $client->taxpayer('30500010912');

        $this->assertNotNull($taxpayer);
        $this->assertNull($taxpayer->name);
        $this->assertSame(['ws_sr_constancia_inscripcion'], $taxpayer->source);
        $this->assertSame([], $this->cache->keys(), 'A partial answer is not cached.');

        $client->taxpayer('30500010912');

        $this->assertSame(['30500010912', '30500010912'], $this->padron->requests);
        $this->assertSame(['30500010912', '30500010912'], $this->padron->requestsA13);
    }

    public function test_a_missing_taxpayer_is_not_cached(): void
    {
        $this->padron->script('not_found');

        $client = $this->client($this->cache);

        $this->assertNull($client->taxpayer('30500010912'));
        $this->assertNull($client->taxpayer('30500010912'));
        $this->assertSame([], $this->cache->keys());
        $this->assertCount(2, $this->padron->requests);
    }

    public function test_a_complete_constancia_does_not_ask_padron_a13(): void
    {
        $this->padron->put(new Taxpayer(
            '30500010912',
            'JURIDICA',
            'DISTRIBUIDORA DEL SUR S.A.',
            'AV CORRIENTES 1234',
            'ACTIVO',
            \Ceneka\Arca\Enums\ReceptorVatCondition::ResponsableInscripto,
            null,
        ));

        $taxpayer = $this->client()->taxpayer('30500010912');

        $this->assertNotNull($taxpayer);
        $this->assertSame([], $this->padron->requestsA13);
    }

    public function test_the_metadata_reaches_the_call_context(): void
    {
        $wsfe = new RecordingWsfeGateway($this->wsfe);
        $client = $this->client(null, $wsfe);

        $client->lastAuthorized(3, 11, ['issuer_id' => '7', 'document_id' => '9']);

        $this->assertCount(1, $wsfe->contexts);
        $this->assertSame(Environment::Testing, $wsfe->contexts[0]->environment);
        $this->assertSame(['issuer_id' => '7', 'document_id' => '9'], $wsfe->contexts[0]->metadata);
    }

    private function client(?CacheInterface $cache = null, ?WsfeGateway $wsfe = null): ArcaClient
    {
        $options = new ArcaOptions();

        return new ArcaClient(
            $this->identity,
            $wsfe ?? $this->wsfe,
            $this->padron,
            new TicketManager($this->wsaa, new InMemoryTicketStore(), new NullLock(), $options),
            $options,
            $cache,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(int $number = 1): array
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

    private function incompleteConstancia(): Taxpayer
    {
        return new Taxpayer('30500010912', 'JURIDICA', null, null, null, null, null);
    }

    private function persona(): Taxpayer
    {
        return new Taxpayer(
            '30500010912',
            'JURIDICA',
            'DISTRIBUIDORA DEL SUR S.A.',
            'AV CORRIENTES 1234',
            'ACTIVO',
            null,
            null,
            [],
            [Taxpayer::PADRON_A13],
        );
    }
}
