<?php

namespace Ceneka\Arca\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

/**
 * The taxpayer lookup against ARCA's homologación environment.
 */
#[Group('integration')]
final class PadronIntegrationTest extends IntegrationTestCase
{
    public function test_the_issuers_own_cuit_is_read_from_the_padron(): void
    {
        $taxpayer = $this->client()->taxpayer((string) self::env('ARCA_TEST_TAXPAYER_CUIT') ?: (string) self::env('ARCA_TEST_CUIT'));

        $this->assertNotNull($taxpayer);
        $this->assertSame((string) self::env('ARCA_TEST_CUIT'), $taxpayer->cuit);
        $this->assertNotSame('', $taxpayer->personType);
    }
}
