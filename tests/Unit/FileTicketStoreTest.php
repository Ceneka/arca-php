<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Tickets\FileTicketStore;
use Ceneka\Arca\Wsaa\IssuedTicket;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class FileTicketStoreTest extends TestCase
{
    private string $directory;

    private FileTicketStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/arca-php-store-'.bin2hex(random_bytes(6));
        $this->store = new FileTicketStore($this->directory);
    }

    protected function tearDown(): void
    {
        $this->delete($this->directory);

        parent::tearDown();
    }

    public function test_it_stores_and_reads_a_ticket(): void
    {
        $ticket = new IssuedTicket(
            'token',
            'sign',
            new DateTimeImmutable('2026-11-26T11:55:00-03:00'),
            new DateTimeImmutable('2026-11-26T23:55:00-03:00'),
        );

        $this->store->put('issuer-1', 'wsfe', $ticket);

        $stored = $this->store->get('issuer-1', 'wsfe');

        $this->assertNotNull($stored);
        $this->assertSame('token', $stored->token);
        $this->assertSame('sign', $stored->sign);
        $this->assertSame(
            '2026-11-26T23:55:00-03:00',
            $stored->expiresAt->setTimezone(new DateTimeZone('-03:00'))->format('c'),
        );
    }

    public function test_tickets_are_kept_per_identity_and_service(): void
    {
        $this->store->put('issuer-1', 'wsfe', $this->ticket('one'));
        $this->store->put('issuer-1', 'ws_sr_constancia_inscripcion', $this->ticket('two'));
        $this->store->put('issuer-2', 'wsfe', $this->ticket('three'));

        $this->assertSame('one', $this->store->get('issuer-1', 'wsfe')?->token);
        $this->assertSame('two', $this->store->get('issuer-1', 'ws_sr_constancia_inscripcion')?->token);
        $this->assertSame('three', $this->store->get('issuer-2', 'wsfe')?->token);
        $this->assertNull($this->store->get('issuer-2', 'ws_sr_constancia_inscripcion'));
    }

    public function test_forget_drops_only_that_ticket(): void
    {
        $this->store->put('issuer-1', 'wsfe', $this->ticket('one'));
        $this->store->put('issuer-1', 'padron', $this->ticket('two'));

        $this->store->forget('issuer-1', 'wsfe');

        $this->assertNull($this->store->get('issuer-1', 'wsfe'));
        $this->assertSame('two', $this->store->get('issuer-1', 'padron')?->token);
    }

    public function test_it_creates_the_directory_and_writes_files_only_the_owner_can_read(): void
    {
        $this->store->put('issuer-1', 'wsfe', $this->ticket('one'));

        $files = glob($this->directory.'/*.json');

        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $this->assertSame(0600, fileperms($files[0]) & 0777);
    }

    public function test_an_identity_with_path_characters_is_still_one_safe_file(): void
    {
        $identity = 'account/1:issuer@example.com..';

        $this->store->put($identity, 'wsfe', $this->ticket('one'));

        $files = glob($this->directory.'/*.json');

        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $this->assertSame('one', $this->store->get($identity, 'wsfe')?->token);
    }

    public function test_an_unreadable_file_is_a_miss(): void
    {
        $this->store->put('issuer-1', 'wsfe', $this->ticket('one'));

        $files = glob($this->directory.'/*.json');
        $this->assertIsArray($files);
        file_put_contents($files[0], '{not json');

        $this->assertNull($this->store->get('issuer-1', 'wsfe'));
    }

    public function test_a_missing_ticket_is_null(): void
    {
        $this->assertNull($this->store->get('issuer-1', 'wsfe'));
    }

    private function ticket(string $token): IssuedTicket
    {
        $now = new DateTimeImmutable();

        return new IssuedTicket($token, "sign-{$token}", $now, $now->modify('+12 hours'));
    }

    private function delete(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);

        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;

            if (is_dir($path)) {
                $this->delete($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }
}
