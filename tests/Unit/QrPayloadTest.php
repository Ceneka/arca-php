<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Enums\DocumentType;
use Ceneka\Arca\Qr\QrPayload;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class QrPayloadTest extends TestCase
{
    public function test_the_payload_has_the_fields_rg_4892_requires(): void
    {
        $payload = (new QrPayload(
            issuedOn: new DateTimeImmutable('2026-11-26'),
            issuerCuit: '30712345671',
            pointOfSale: 3,
            voucherType: 11,
            number: 7,
            total: '150000.00',
            cae: '76470123456789',
            documentType: DocumentType::Cuil,
            documentNumber: '20123456786',
        ))->toArray();

        $this->assertSame([
            'ver' => 1,
            'fecha' => '2026-11-26',
            'cuit' => 30712345671,
            'ptoVta' => 3,
            'tipoCmp' => 11,
            'nroCmp' => 7,
            'importe' => 150000.0,
            'moneda' => 'PES',
            'ctz' => 1.0,
            'tipoDocRec' => 86,
            'nroDocRec' => 20123456786,
            'tipoCodAut' => 'E',
            'codAut' => 76470123456789,
        ], $payload);
    }

    public function test_a_final_consumer_has_no_document_in_the_payload(): void
    {
        $payload = (new QrPayload(
            issuedOn: new DateTimeImmutable('2026-11-26 23:00:00'),
            issuerCuit: '30712345671',
            pointOfSale: 3,
            voucherType: 11,
            number: 8,
            total: '10.50',
            cae: '76470123456790',
            documentType: DocumentType::ConsumidorFinal,
            documentNumber: '0',
        ))->toArray();

        $this->assertArrayNotHasKey('tipoDocRec', $payload);
        $this->assertArrayNotHasKey('nroDocRec', $payload);
        $this->assertSame(10.5, $payload['importe']);
    }

    public function test_the_url_encodes_the_payload_as_base64(): void
    {
        $qr = new QrPayload(
            issuedOn: new DateTimeImmutable('2026-11-26'),
            issuerCuit: '30712345671',
            pointOfSale: 3,
            voucherType: 11,
            number: 7,
            total: '150000.00',
            cae: '76470123456789',
            documentType: DocumentType::Cuil,
            documentNumber: '20123456786',
            currency: 'USD',
            exchangeRate: '1040.50',
        );

        $url = $qr->url();
        $prefix = QrPayload::DEFAULT_BASE_URL.'?p=';

        $this->assertStringStartsWith($prefix, $url);
        $this->assertEquals(
            $qr->toArray(),
            json_decode((string) base64_decode(substr($url, strlen($prefix)), true), true),
        );
    }

    public function test_the_base_url_can_be_overridden(): void
    {
        $qr = new QrPayload(
            issuedOn: new DateTimeImmutable('2026-11-26'),
            issuerCuit: '30712345671',
            pointOfSale: 3,
            voucherType: 11,
            number: 7,
            total: '1.00',
            cae: '1',
        );

        $this->assertStringStartsWith('https://example.test/qr/?p=', $qr->url('https://example.test/qr/'));
    }
}
