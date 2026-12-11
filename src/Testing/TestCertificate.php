<?php

namespace Ceneka\Arca\Testing;

use Ceneka\Arca\Certificates;
use Ceneka\Arca\Internal\OpenSslConfig;
use RuntimeException;

/**
 * A self-signed key/certificate pair shaped like ARCA's (serialNumber =
 * "CUIT …"), for tests that need real PEM material. Keys are cached per CUIT
 * because RSA generation is slow.
 */
final class TestCertificate
{
    /** @var array<string, array{key: string, certificate: string}> */
    private static array $cache = [];

    /**
     * @return array{key: string, certificate: string}
     */
    public static function for(string $cuit, int $days = 365): array
    {
        $cacheKey = "{$cuit}:{$days}";

        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        $key = Certificates::generatePrivateKey();
        $csr = Certificates::certificateRequest($key, $cuit, 'Test', 'arca-php');
        $options = ['digest_alg' => 'sha256'];
        $certificate = @openssl_csr_sign($csr, null, $key, $days, $options);

        if ($certificate === false) {
            $config = OpenSslConfig::path();

            if ($config !== null) {
                $certificate = @openssl_csr_sign($csr, null, $key, $days, [...$options, 'config' => $config]);
            }
        }

        $pem = '';

        if ($certificate === false || ! @openssl_x509_export($certificate, $pem)) {
            throw new RuntimeException('Could not sign the test certificate.');
        }

        return self::$cache[$cacheKey] = ['key' => $key, 'certificate' => $pem];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
