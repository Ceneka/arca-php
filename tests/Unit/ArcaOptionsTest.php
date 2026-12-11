<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\CallContext;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Identity;
use Ceneka\Arca\Soap\SoapClientFactory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArcaOptionsTest extends TestCase
{
    public function test_the_default_endpoints_are_still_the_afip_hosts(): void
    {
        foreach ([Environment::Testing, Environment::Production] as $environment) {
            foreach ([
                $environment->wsaaUrl(),
                $environment->wsfeUrl(),
                $environment->padronUrl(),
                $environment->padronA13Url(),
            ] as $url) {
                $this->assertStringContainsString('afip.gov.ar', $url);
                $this->assertStringNotContainsString('arca.gob.ar', $url);
            }
        }
    }

    public function test_the_environment_endpoints_are_the_official_ones(): void
    {
        $this->assertSame('https://wsaahomo.afip.gov.ar/ws/services/LoginCms', Environment::Testing->wsaaUrl());
        $this->assertSame('https://wswhomo.afip.gov.ar/wsfev1/service.asmx', Environment::Testing->wsfeUrl());
        $this->assertSame('https://wsaa.afip.gov.ar/ws/services/LoginCms', Environment::Production->wsaaUrl());
        $this->assertSame('https://servicios1.afip.gov.ar/wsfev1/service.asmx', Environment::Production->wsfeUrl());
    }

    public function test_endpoints_can_be_overridden_per_environment_and_service(): void
    {
        $options = new ArcaOptions(endpoints: [
            'testing' => ['wsfe' => 'https://example.test/wsfe'],
        ]);

        $this->assertSame('https://example.test/wsfe', $options->wsfeUrl(Environment::Testing));
        $this->assertSame(Environment::Testing->wsaaUrl(), $options->wsaaUrl(Environment::Testing));
        $this->assertSame(Environment::Production->wsfeUrl(), $options->wsfeUrl(Environment::Production));
    }

    public function test_the_wsdl_files_ship_with_the_package(): void
    {
        $options = new ArcaOptions();

        foreach (['wsaa', 'wsfe', 'padron', 'padron_a13'] as $service) {
            $this->assertFileExists($options->wsdl($service));
        }
    }

    public function test_wsdl_paths_can_be_overridden(): void
    {
        $options = new ArcaOptions(wsdlPaths: ['wsfe' => '/tmp/custom.wsdl']);

        $this->assertSame('/tmp/custom.wsdl', $options->wsdl('wsfe'));
        $this->assertFileExists($options->wsdl('wsaa'));
    }

    public function test_an_unknown_service_has_no_wsdl(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->wsdlFor('unknown');
    }

    public function test_the_tls_and_timing_defaults_are_the_safe_ones(): void
    {
        $options = new ArcaOptions();

        $this->assertSame('ECDHE-RSA-AES256-GCM-SHA384:ECDHE-RSA-AES128-GCM-SHA256', $options->sslCiphers);
        $this->assertSame(15, $options->connectionTimeout);
        $this->assertSame(45, $options->responseTimeout);
        $this->assertSame(15, $options->ticketRefreshMarginMinutes);
        $this->assertSame(43200, $options->ticketTtlSeconds);
        $this->assertSame('ws_sr_constancia_inscripcion', $options->padronService);
        $this->assertSame('ws_sr_padron_a13', $options->padronA13Service);
        $this->assertSame(86400, $options->taxpayerCacheSeconds);
    }

    public function test_the_factory_uses_the_overridden_endpoint(): void
    {
        $options = new ArcaOptions(endpoints: ['testing' => ['padron' => 'https://example.test/padron']]);
        $factory = new SoapClientFactory($options);

        $this->assertSame('https://example.test/padron', $factory->location('padron', Environment::Testing));
        $this->assertSame(Environment::Testing->wsfeUrl(), $factory->location('wsfe', Environment::Testing));
    }

    public function test_the_identity_key_can_be_set_and_defaults_to_environment_and_cuit(): void
    {
        $identity = new Identity('30712345671', 'cert', 'key', Environment::Testing);
        $custom = new Identity('30712345671', 'cert', 'key', Environment::Testing, 'issuer-42');

        $this->assertSame('testing:30712345671', $identity->key);
        $this->assertSame('issuer-42', $custom->key);
        $this->assertTrue($identity->hasCredentials());
        $this->assertFalse((new Identity('30712345671', '', ' ', Environment::Testing))->hasCredentials());
    }

    public function test_the_call_context_metadata_is_merged(): void
    {
        $context = new CallContext(Environment::Production, ['issuer_id' => '1']);
        $merged = $context->withMetadata(['document_id' => '2']);

        $this->assertSame(['issuer_id' => '1', 'document_id' => '2'], $merged->metadata);
        $this->assertSame(Environment::Production, $merged->environment);
        $this->assertSame(['issuer_id' => '1'], $context->metadata);
    }

    public function test_a_service_error_lists_its_codes(): void
    {
        $error = new ArcaServiceException([
            ['code' => 10016, 'message' => 'Not the next number'],
            ['code' => 602, 'message' => 'No such voucher'],
        ]);

        $this->assertTrue($error->hasCode(602));
        $this->assertTrue($error->hasCode(10016, 500));
        $this->assertFalse($error->hasCode(600));
        $this->assertSame('[10016] Not the next number [602] No such voucher', $error->getMessage());
    }

    private function wsdlFor(string $service): string
    {
        return (new ArcaOptions())->wsdl($service);
    }
}
