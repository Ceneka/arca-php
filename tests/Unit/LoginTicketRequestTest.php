<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Testing\TestCertificate;
use Ceneka\Arca\Wsaa\IssuedTicket;
use Ceneka\Arca\Wsaa\LoginTicketRequest;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class LoginTicketRequestTest extends TestCase
{
    public function test_the_tra_has_no_source_or_destination_and_a_safe_window(): void
    {
        $now = new DateTimeImmutable('2026-11-26 12:00:00', new DateTimeZone('America/Argentina/Buenos_Aires'));
        $xml = simplexml_load_string(LoginTicketRequest::xml('wsfe', $now));

        $this->assertNotFalse($xml);
        $this->assertSame('wsfe', (string) $xml->service);
        $this->assertSame('2026-11-26T11:55:00-03:00', (string) $xml->header->generationTime);
        $this->assertSame('2026-11-26T12:10:00-03:00', (string) $xml->header->expirationTime);
        $this->assertFalse(isset($xml->header->source));
        $this->assertFalse(isset($xml->header->destination));
    }

    public function test_the_tra_uses_the_current_time_by_default(): void
    {
        $before = time();
        $xml = simplexml_load_string(LoginTicketRequest::xml('wsfe'));
        $after = time();

        $this->assertNotFalse($xml);
        $uniqueId = (int) $xml->header->uniqueId;
        $this->assertGreaterThanOrEqual($before, $uniqueId);
        $this->assertLessThanOrEqual($after, $uniqueId);
    }

    public function test_the_tra_is_signed_as_an_attached_cms(): void
    {
        $credentials = TestCertificate::for('30712345671');
        $xml = LoginTicketRequest::xml('wsfe', new DateTimeImmutable());

        $cms = LoginTicketRequest::sign($xml, $credentials['certificate'], $credentials['key']);
        $der = base64_decode($cms, true);

        $this->assertNotFalse($der);
        $this->assertSame("\x30", $der[0], 'A CMS is an ASN.1 SEQUENCE.');
        $this->assertStringContainsString('<loginTicketRequest', $der, 'The TRA travels inside the CMS (not detached).');

        // OpenSSL itself verifies the signature against the certificate.
        $dir = sys_get_temp_dir();
        $input = (string) tempnam($dir, 'cms');
        $content = (string) tempnam($dir, 'out');
        $signer = (string) tempnam($dir, 'crt');
        file_put_contents($input, $der);

        $verified = openssl_cms_verify($input, OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY, $signer, [], null, $content, null, null, OPENSSL_ENCODING_DER);

        $this->assertTrue($verified, (string) openssl_error_string());
        $this->assertStringContainsString('<service>wsfe</service>', (string) file_get_contents($content));
        $this->assertSame(
            openssl_x509_fingerprint($credentials['certificate']),
            openssl_x509_fingerprint((string) file_get_contents($signer)),
        );

        @unlink($input);
        @unlink($content);
        @unlink($signer);
    }

    public function test_the_ticket_response_is_read(): void
    {
        $ticket = IssuedTicket::fromXml(<<<'XML'
            <?xml version="1.0" encoding="UTF-8" standalone="yes"?>
            <loginTicketResponse version="1.0">
                <header>
                    <source>CN=wsaahomo, O=AFIP, C=AR, SERIALNUMBER=CUIT 33693450239</source>
                    <destination>SERIALNUMBER=CUIT 30712345671, CN=facturador</destination>
                    <uniqueId>1234567</uniqueId>
                    <generationTime>2026-11-26T11:55:00.000-03:00</generationTime>
                    <expirationTime>2026-11-26T23:55:00.000-03:00</expirationTime>
                </header>
                <credentials>
                    <token>PD94bWwgdmVy</token>
                    <sign>R7xg2fV</sign>
                </credentials>
            </loginTicketResponse>
            XML);

        $this->assertSame('PD94bWwgdmVy', $ticket->token);
        $this->assertSame('R7xg2fV', $ticket->sign);
        $this->assertSame(
            '2026-11-27T02:55:00+00:00',
            $ticket->expiresAt->setTimezone(new DateTimeZone('UTC'))->format('c'),
        );
    }

    public function test_an_unreadable_ticket_is_rejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        IssuedTicket::fromXml('<loginTicketResponse><header/></loginTicketResponse>');
    }

    public function test_a_ticket_is_usable_until_the_refresh_margin(): void
    {
        $now = new DateTimeImmutable('2026-11-26 12:00:00');

        $ticket = new IssuedTicket(
            'token',
            'sign',
            $now,
            $now->modify('+60 minutes'),
        );

        $this->assertTrue($ticket->isUsable($now, 15));
        $this->assertFalse($ticket->isUsable($now, 90));
        $this->assertTrue($ticket->isUsable($now->modify('+40 minutes'), 15));
        $this->assertFalse($ticket->isExpired($now));
        $this->assertTrue($ticket->isExpired($now->modify('+61 minutes')));
    }
}
