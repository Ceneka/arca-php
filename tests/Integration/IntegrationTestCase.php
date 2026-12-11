<?php

namespace Ceneka\Arca\Tests\Integration;

use Ceneka\Arca\ArcaClient;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Identity;
use Ceneka\Arca\Tickets\FileLock;
use Ceneka\Arca\Tickets\FileTicketStore;
use PHPUnit\Framework\TestCase;

/**
 * Base for the tests that talk to ARCA's homologación environment.
 *
 * They need a real certificate delegated to WSFEv1 and the padrón:
 * ARCA_TEST_CUIT, ARCA_TEST_CERT and ARCA_TEST_KEY (PEM content, or base64 of
 * the PEM). Without them every test skips, except the WSFEv1 health check.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected function requireCredentials(): void
    {
        if (self::env('ARCA_TEST_CUIT') === null
            || self::pem('ARCA_TEST_CERT') === null
            || self::pem('ARCA_TEST_KEY') === null) {
            $this->markTestSkipped('Set ARCA_TEST_CUIT, ARCA_TEST_CERT and ARCA_TEST_KEY to run against ARCA homologación.');
        }
    }

    protected function identity(): Identity
    {
        $this->requireCredentials();

        return new Identity(
            cuit: (string) self::env('ARCA_TEST_CUIT'),
            certificate: (string) self::pem('ARCA_TEST_CERT'),
            privateKey: (string) self::pem('ARCA_TEST_KEY'),
            environment: Environment::Testing,
            key: 'integration',
        );
    }

    protected function client(): ArcaClient
    {
        $directory = sys_get_temp_dir().'/arca-php-integration';

        return ArcaClient::create(
            $this->identity(),
            ticketStore: new FileTicketStore($directory.'/tickets'),
            lock: new FileLock($directory.'/locks'),
        );
    }

    protected function pointOfSale(): int
    {
        return (int) (self::env('ARCA_TEST_POINT_OF_SALE') ?? '1');
    }

    protected static function env(string $name): ?string
    {
        $value = getenv($name);

        if ($value === false) {
            $value = $_SERVER[$name] ?? null;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * The PEM in an environment variable, either as is or base64 encoded
     * (secrets are usually stored as one-line base64).
     */
    protected static function pem(string $name): ?string
    {
        $value = self::env($name);

        if ($value === null) {
            return null;
        }

        $value = str_replace('\n', "\n", $value);

        if (str_contains($value, '-----BEGIN')) {
            return $value;
        }

        $decoded = base64_decode($value, true);

        return is_string($decoded) && str_contains($decoded, '-----BEGIN') ? $decoded : null;
    }
}
