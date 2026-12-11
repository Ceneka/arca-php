<?php

namespace Ceneka\Arca;

use Ceneka\Arca\Exceptions\InvalidCertificateException;
use Ceneka\Arca\Internal\OpenSslConfig;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The certificate onboarding flow, without any storage: generate the private
 * key (it never leaves the host), build the CSR ARCA signs, install the answer
 * and check that a key and certificate belong together.
 *
 * The subject mirrors the one the ARCA portal expects: the CUIT as
 * serialNumber ("CUIT nnnn"), the organization and an alias as common name.
 * The alias is the name the certificate is listed under in the ARCA portal.
 */
final class Certificates
{
    private function __construct() {}

    /**
     * A new RSA 2048 private key, PEM encoded and unencrypted (OpenSSL reads
     * it that way; encrypt it at rest in the host application).
     */
    public static function generatePrivateKey(int $bits = 2048): string
    {
        $options = [
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $key = @openssl_pkey_new($options);

        if ($key === false) {
            $key = @openssl_pkey_new(self::withSystemConfig($options));
        }

        if ($key === false || ! self::exportPrivateKey($key, $pem)) {
            throw new InvalidCertificateException(
                'Could not generate the private key: '.self::opensslErrors(),
                'private_key',
            );
        }

        return $pem;
    }

    /**
     * The CSR to upload to ARCA, PEM encoded.
     *
     * @param  string  $organizationName  the legal name of the taxpayer
     * @param  string  $alias  the alias the certificate will be listed under in the ARCA portal
     */
    public static function certificateRequest(string $privateKey, string $cuit, string $organizationName, string $alias): string
    {
        $key = @openssl_pkey_get_private($privateKey);

        if ($key === false) {
            throw new InvalidCertificateException(
                'The private key could not be read (it must be an unencrypted PEM).',
                'private_key',
            );
        }

        $subject = [
            'countryName' => 'AR',
            'organizationName' => $organizationName,
            'commonName' => $alias,
            'serialNumber' => "CUIT {$cuit}",
        ];
        $options = ['digest_alg' => 'sha256'];

        $csr = @openssl_csr_new($subject, $key, $options);

        if ($csr === false) {
            $csr = @openssl_csr_new($subject, $key, self::withSystemConfig($options));
        }

        if ($csr === false) {
            throw new InvalidCertificateException(
                'Could not create the certificate request: '.self::opensslErrors(),
                'csr',
            );
        }

        $pem = '';

        if (! @openssl_csr_export($csr, $pem)) {
            throw new InvalidCertificateException(
                'Could not export the certificate request: '.self::opensslErrors(),
                'csr',
            );
        }

        return $pem;
    }

    /**
     * Check that a certificate can be installed: the private key is readable,
     * the certificate is a valid PEM, they match, the CUIT matches and it has
     * not expired. Returns what the certificate says.
     *
     * @throws InvalidCertificateException
     */
    public static function validate(
        string $certificate,
        string $privateKey,
        ?string $expectedCuit = null,
        ?DateTimeInterface $now = null,
    ): CertificateInfo {
        if (@openssl_pkey_get_private($privateKey) === false) {
            throw new InvalidCertificateException(
                'The private key could not be read (it must be an unencrypted PEM).',
                'private_key',
            );
        }

        $x509 = @openssl_x509_read($certificate);

        if ($x509 === false) {
            throw new InvalidCertificateException('The certificate is not a valid PEM certificate.', 'certificate');
        }

        if (! @openssl_x509_check_private_key($x509, $privateKey)) {
            throw new InvalidCertificateException('The certificate does not match the private key.', 'certificate');
        }

        $info = self::parse($certificate);

        if ($expectedCuit !== null && ! str_contains((string) $info->serialNumber, $expectedCuit)) {
            throw new InvalidCertificateException(
                "The certificate is for \"{$info->serialNumber}\", not CUIT {$expectedCuit}.",
                'certificate',
            );
        }

        if ($info->isExpired($now)) {
            throw new InvalidCertificateException('The certificate has expired.', 'certificate');
        }

        return $info;
    }

    /**
     * Parse a certificate without validating it.
     *
     * @throws InvalidCertificateException
     */
    public static function parse(string $certificate): CertificateInfo
    {
        $x509 = @openssl_x509_read($certificate);

        if ($x509 === false) {
            throw new InvalidCertificateException('The certificate is not a valid PEM certificate.', 'certificate');
        }

        $info = @openssl_x509_parse($x509);

        if ($info === false) {
            throw new InvalidCertificateException('The certificate could not be parsed.', 'certificate');
        }

        $subject = [];

        foreach ((array) ($info['subject'] ?? []) as $key => $value) {
            if (is_scalar($value)) {
                $subject[(string) $key] = (string) $value;
            }
        }

        $serialNumber = $subject['serialNumber'] ?? null;
        $cuit = $serialNumber !== null && preg_match('/CUIT[:\s]*(\d{11})/i', $serialNumber, $matches) === 1
            ? $matches[1]
            : null;

        return new CertificateInfo(
            subject: $subject,
            serialNumber: $serialNumber,
            cuit: $cuit,
            validFrom: DateTimeImmutable::createFromTimestamp((int) ($info['validFrom_time_t'] ?? 0)),
            expiresAt: DateTimeImmutable::createFromTimestamp((int) ($info['validTo_time_t'] ?? 0)),
        );
    }

    /**
     * The system OpenSSL configuration, to retry an operation whose default
     * configuration file is missing on this PHP build.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function withSystemConfig(array $options): array
    {
        $config = OpenSslConfig::path();

        return $config === null ? $options : $options + ['config' => $config];
    }

    private static function exportPrivateKey(\OpenSSLAsymmetricKey $key, ?string &$pem): bool
    {
        if (@openssl_pkey_export($key, $pem)) {
            return true;
        }

        $config = OpenSslConfig::path();

        return $config !== null && @openssl_pkey_export($key, $pem, null, ['config' => $config]);
    }

    private static function opensslErrors(): string
    {
        $errors = [];

        while ($error = openssl_error_string()) {
            $errors[] = $error;
        }

        return implode('; ', $errors) ?: 'unknown OpenSSL error';
    }
}
