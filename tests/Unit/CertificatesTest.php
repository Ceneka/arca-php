<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Certificates;
use Ceneka\Arca\Exceptions\InvalidCertificateException;
use Ceneka\Arca\Testing\TestCertificate;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CertificatesTest extends TestCase
{
    public function test_it_generates_an_rsa_2048_private_key(): void
    {
        $key = Certificates::generatePrivateKey();
        $parsed = openssl_pkey_get_private($key);

        $this->assertStringContainsString('BEGIN PRIVATE KEY', $key);
        $this->assertNotFalse($parsed);
        $this->assertSame(2048, openssl_pkey_get_details($parsed)['bits'] ?? 0);
    }

    public function test_it_builds_the_csr_the_arca_portal_expects(): void
    {
        $key = Certificates::generatePrivateKey();
        $csr = Certificates::certificateRequest($key, '30712345671', 'ACME SA', 'acme');

        $this->assertStringContainsString('BEGIN CERTIFICATE REQUEST', $csr);

        $subject = openssl_csr_get_subject($csr);

        $this->assertIsArray($subject);
        $this->assertSame('AR', $subject['C'] ?? null);
        $this->assertSame('ACME SA', $subject['O'] ?? null);
        $this->assertSame('acme', $subject['CN'] ?? null);
        $this->assertSame('CUIT 30712345671', $subject['serialNumber'] ?? null);
    }

    public function test_it_validates_a_matching_pair_and_reads_the_certificate(): void
    {
        $pair = TestCertificate::for('30712345671');

        $info = Certificates::validate($pair['certificate'], $pair['key'], '30712345671');

        $this->assertSame('CUIT 30712345671', $info->serialNumber);
        $this->assertSame('30712345671', $info->cuit);
        $this->assertSame('arca-php', $info->commonName());
        $this->assertFalse($info->isExpired());
        $this->assertStringContainsString('CUIT 30712345671', $info->subjectName());
    }

    public function test_a_certificate_from_another_key_is_rejected(): void
    {
        $pair = TestCertificate::for('30712345671');
        $other = TestCertificate::for('20123456786');

        try {
            Certificates::validate($pair['certificate'], $other['key'], '30712345671');
            $this->fail('A mismatched private key must be rejected.');
        } catch (InvalidCertificateException $e) {
            $this->assertSame('certificate', $e->field);
            $this->assertStringContainsString('does not match', $e->getMessage());
        }
    }

    public function test_an_unreadable_private_key_is_rejected(): void
    {
        $pair = TestCertificate::for('30712345671');

        try {
            Certificates::validate($pair['certificate'], 'not-a-key', '30712345671');
            $this->fail('An unreadable private key must be rejected.');
        } catch (InvalidCertificateException $e) {
            $this->assertSame('private_key', $e->field);
        }
    }

    public function test_a_certificate_that_is_not_a_pem_is_rejected(): void
    {
        $pair = TestCertificate::for('30712345671');

        try {
            Certificates::validate('not-a-certificate', $pair['key'], '30712345671');
            $this->fail('A non-PEM certificate must be rejected.');
        } catch (InvalidCertificateException $e) {
            $this->assertSame('certificate', $e->field);
        }
    }

    public function test_a_certificate_for_another_cuit_is_rejected(): void
    {
        $pair = TestCertificate::for('30712345671');

        try {
            Certificates::validate($pair['certificate'], $pair['key'], '20123456786');
            $this->fail('A certificate for another CUIT must be rejected.');
        } catch (InvalidCertificateException $e) {
            $this->assertSame('certificate', $e->field);
            $this->assertStringContainsString('not CUIT 20123456786', $e->getMessage());
        }
    }

    public function test_an_expired_certificate_is_rejected(): void
    {
        $pair = TestCertificate::for('30712345671', 1);

        try {
            Certificates::validate($pair['certificate'], $pair['key'], '30712345671', new DateTimeImmutable('+2 days'));
            $this->fail('An expired certificate must be rejected.');
        } catch (InvalidCertificateException $e) {
            $this->assertSame('certificate', $e->field);
            $this->assertStringContainsString('expired', $e->getMessage());
        }
    }

}
