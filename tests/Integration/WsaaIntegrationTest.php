<?php

namespace Ceneka\Arca\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

/**
 * WSAA login against ARCA's homologación environment.
 */
#[Group('integration')]
final class WsaaIntegrationTest extends IntegrationTestCase
{
    public function test_a_ticket_is_issued_and_reused(): void
    {
        $client = $this->client();

        $first = $client->tickets()->credentials($this->identity());

        $this->assertNotSame('', $first->token);
        $this->assertNotSame('', $first->sign);
        $this->assertSame((string) self::env('ARCA_TEST_CUIT'), $first->cuit);

        $second = $client->tickets()->credentials($this->identity());

        $this->assertSame($first->token, $second->token, 'A stored, usable ticket is not requested again.');
    }
}
