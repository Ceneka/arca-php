<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Soap\Redactor;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    private Redactor $redactor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redactor = new Redactor();
    }

    public function test_it_redacts_wsfe_token_and_sign(): void
    {
        $xml = '<soap:Envelope><ns1:Auth><ns1:Token>secret-token</ns1:Token><ns1:Sign>secret-sign</ns1:Sign></ns1:Auth></soap:Envelope>';

        $redacted = (string) $this->redactor->redact($xml);

        $this->assertStringNotContainsString('secret-token', $redacted);
        $this->assertStringNotContainsString('secret-sign', $redacted);
        $this->assertStringContainsString('<ns1:Token>[redacted]</ns1:Token>', $redacted);
        $this->assertStringContainsString('<ns1:Sign>[redacted]</ns1:Sign>', $redacted);
    }

    public function test_it_redacts_the_lower_case_padron_spelling(): void
    {
        $xml = '<token>secret-token</token><sign>secret-sign</sign>';

        $redacted = (string) $this->redactor->redact($xml);

        $this->assertStringNotContainsString('secret-token', $redacted);
        $this->assertStringNotContainsString('secret-sign', $redacted);
        $this->assertStringContainsString('<token>[redacted]</token>', $redacted);
        $this->assertStringContainsString('<sign>[redacted]</sign>', $redacted);
    }

    public function test_it_redacts_the_escaped_ticket_of_the_wsaa_answer(): void
    {
        $xml = '&lt;loginTicketResponse&gt;&lt;credentials&gt;&lt;token&gt;secret-token&lt;/token&gt;&lt;sign&gt;secret-sign&lt;/sign&gt;&lt;/credentials&gt;&lt;/loginTicketResponse&gt;';

        $redacted = (string) $this->redactor->redact($xml);

        $this->assertStringNotContainsString('secret-token', $redacted);
        $this->assertStringNotContainsString('secret-sign', $redacted);
        $this->assertStringContainsString('&lt;token&gt;[redacted]&lt;/token&gt;', $redacted);
        $this->assertStringContainsString('&lt;sign&gt;[redacted]&lt;/sign&gt;', $redacted);
    }

    public function test_it_omits_the_signed_cms_of_the_wsaa_request(): void
    {
        $xml = '<ns1:loginCms><ns1:in0>MIIJ...cms...</ns1:in0></ns1:loginCms>';

        $redacted = (string) $this->redactor->redact($xml);

        $this->assertStringNotContainsString('MIIJ', $redacted);
        $this->assertStringContainsString('<ns1:in0>[cms omitted]</ns1:in0>', $redacted);
    }

    public function test_it_keeps_the_rest_of_the_exchange(): void
    {
        $xml = '<FECAESolicitar><Auth><Token>x</Token></Auth><ImpTotal>100.00</ImpTotal></FECAESolicitar>';

        $redacted = (string) $this->redactor->redact($xml);

        $this->assertStringContainsString('<ImpTotal>100.00</ImpTotal>', $redacted);
        $this->assertStringContainsString('<Token>[redacted]</Token>', $redacted);
    }

    public function test_null_stays_null(): void
    {
        $this->assertNull($this->redactor->redact(null));
    }
}
