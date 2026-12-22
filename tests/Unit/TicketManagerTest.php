<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Identity;
use Ceneka\Arca\Testing\FakeWsaa;
use Ceneka\Arca\Tests\Support\RecordingLock;
use Ceneka\Arca\Tickets\InMemoryTicketStore;
use Ceneka\Arca\Tickets\TicketManager;
use Ceneka\Arca\Wsaa\IssuedTicket;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class TicketManagerTest extends TestCase
{
    private Identity $identity;

    private FakeWsaa $wsaa;

    private InMemoryTicketStore $store;

    private RecordingLock $lock;

    private TicketManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->identity = new Identity('30712345671', 'certificate', 'private-key', Environment::Testing, 'issuer-1');
        $this->wsaa = new FakeWsaa();
        $this->store = new InMemoryTicketStore();
        $this->lock = new RecordingLock();
        $this->manager = new TicketManager($this->wsaa, $this->store, $this->lock, new ArcaOptions());
    }

    public function test_a_stored_usable_ticket_is_reused_without_a_login(): void
    {
        $this->store->put($this->identity->key, 'wsfe', $this->ticket('stored-token', '+1 hour'));

        $credentials = $this->manager->credentials($this->identity);

        $this->assertSame('stored-token', $credentials->token);
        $this->assertSame('sign-stored-token', $credentials->sign);
        $this->assertSame('30712345671', $credentials->cuit);
        $this->assertSame(0, $this->wsaa->logins);
        $this->assertSame([], $this->lock->keys, 'A usable ticket does not need the lock.');
    }

    public function test_a_login_carries_the_metadata_of_the_call(): void
    {
        $this->manager->credentials($this->identity, metadata: ['issuer_id' => 'issuer-1']);

        $this->assertSame(['issuer_id' => 'issuer-1'], $this->wsaa->lastContext?->metadata);
    }

    public function test_an_expired_ticket_is_renewed_under_the_lock(): void
    {
        $this->store->put($this->identity->key, 'wsfe', $this->ticket('old', '-1 minute'));

        $credentials = $this->manager->credentials($this->identity);

        $this->assertSame('token-1', $credentials->token);
        $this->assertSame(1, $this->wsaa->logins);
        $this->assertSame(['arca:ticket:issuer-1:wsfe'], $this->lock->keys);
        $this->assertSame('token-1', $this->store->get('issuer-1', 'wsfe')?->token);
    }

    public function test_a_ticket_inside_the_refresh_margin_is_renewed(): void
    {
        $this->store->put($this->identity->key, 'wsfe', $this->ticket('almost', '+5 minutes'));

        $this->assertSame('token-1', $this->manager->credentials($this->identity)->token);
        $this->assertSame(1, $this->wsaa->logins);
    }

    public function test_already_authenticated_reuses_the_stored_ticket_when_it_is_still_valid(): void
    {
        $this->store->put($this->identity->key, 'wsfe', $this->ticket('stored', '+5 minutes'));
        $this->wsaa->script('already_authenticated');

        $credentials = $this->manager->credentials($this->identity);

        $this->assertSame('stored', $credentials->token);
        $this->assertSame(1, $this->wsaa->logins);
    }

    public function test_already_authenticated_without_a_valid_ticket_still_fails(): void
    {
        $this->wsaa->script('already_authenticated');

        $this->expectException(ArcaAuthenticationException::class);

        try {
            $this->manager->credentials($this->identity);
        } finally {
            $this->assertSame(1, $this->wsaa->logins);
        }
    }

    public function test_a_ticket_renewed_by_another_process_while_waiting_is_used(): void
    {
        $this->lock->before(function (): void {
            // Simulates another process that renewed the ticket between the
            // first check and the lock being acquired.
            $this->store->put($this->identity->key, 'wsfe', $this->ticket('other-process', '+1 hour'));
        });

        $credentials = $this->manager->credentials($this->identity);

        $this->assertSame('other-process', $credentials->token);
        $this->assertSame(0, $this->wsaa->logins);
    }

    public function test_forget_drops_the_ticket(): void
    {
        $this->store->put($this->identity->key, 'wsfe', $this->ticket('stored', '+1 hour'));

        $this->manager->forget($this->identity);

        $this->assertNull($this->store->get('issuer-1', 'wsfe'));
        $this->assertSame('token-1', $this->manager->credentials($this->identity)->token);
        $this->assertSame(1, $this->wsaa->logins);
    }

    public function test_each_service_has_its_own_ticket(): void
    {
        $constancia = $this->manager->credentials($this->identity, 'ws_sr_constancia_inscripcion');
        $wsfe = $this->manager->credentials($this->identity, 'wsfe');

        $this->assertSame('token-1', $constancia->token);
        $this->assertSame('token-2', $wsfe->token);
        $this->assertSame(2, $this->wsaa->logins);
        $this->assertSame('arca:ticket:issuer-1:ws_sr_constancia_inscripcion', $this->lock->keys[0]);
    }

    public function test_a_ticket_of_another_identity_is_not_used(): void
    {
        $other = new Identity('20123456786', 'certificate', 'private-key', Environment::Testing, 'issuer-2');
        $this->store->put($other->key, 'wsfe', $this->ticket('other', '+1 hour'));

        $this->assertSame('token-1', $this->manager->credentials($this->identity)->token);
        $this->assertSame(1, $this->wsaa->logins);
    }

    public function test_an_identity_without_credentials_cannot_log_in(): void
    {
        $identity = new Identity('30712345671', '', '', Environment::Testing);

        $this->expectException(ArcaAuthenticationException::class);
        $this->expectExceptionMessage('no certificate and private key');

        $this->manager->credentials($identity);
    }

    public function test_the_default_identity_key_is_the_environment_and_cuit(): void
    {
        $identity = new Identity('30712345671', 'certificate', 'private-key', Environment::Production);

        $this->assertSame('production:30712345671', $identity->key);
    }

    public function test_the_credentials_carry_the_identity_cuit(): void
    {
        $this->store->put($this->identity->key, 'wsfe', $this->ticket('stored-token', '+1 hour'));

        $this->assertSame([
            'Token' => 'stored-token',
            'Sign' => 'sign-stored-token',
            'Cuit' => '30712345671',
        ], $this->manager->credentials($this->identity)->toAuth());
    }

    private function ticket(string $token, string $modifier): IssuedTicket
    {
        $now = new DateTimeImmutable();

        return new IssuedTicket($token, "sign-{$token}", $now, $now->modify($modifier));
    }
}
