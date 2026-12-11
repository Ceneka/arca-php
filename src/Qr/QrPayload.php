<?php

namespace Ceneka\Arca\Qr;

use Ceneka\Arca\Enums\DocumentType;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The QR payload RG 4892/2020 requires on every printed voucher, and the URL
 * that encodes it.
 *
 * The payload is intentionally built from primitives: the host application
 * decides how a printed document is stored. Amounts are decimal strings, as
 * everywhere else in ARCA; only this payload turns them into numbers, because
 * the QR specification defines them as JSON numbers.
 */
final readonly class QrPayload
{
    public const DEFAULT_BASE_URL = 'https://www.arca.gob.ar/fe/qr/';

    /**
     * @param  string  $issuerCuit  the issuer CUIT, 11 digits
     * @param  int  $voucherType  WSFEv1 CbteTipo (see {@see \Ceneka\Arca\Enums\VoucherType})
     * @param  string  $total  the voucher total, 2 decimals
     * @param  string  $cae  the CAE, digits only
     * @param  ?DocumentType  $documentType  the receptor document type; null or ConsumidorFinal leaves it out
     * @param  string  $currency  MonId (PES)
     * @param  string  $exchangeRate  MonCotiz
     */
    public function __construct(
        public DateTimeInterface $issuedOn,
        public string $issuerCuit,
        public int $pointOfSale,
        public int $voucherType,
        public int $number,
        public string $total,
        public string $cae,
        public ?DocumentType $documentType = null,
        public ?string $documentNumber = null,
        public string $currency = 'PES',
        public string $exchangeRate = '1',
    ) {}

    /**
     * @return array<string, int|float|string>
     */
    public function toArray(): array
    {
        $payload = [
            'ver' => 1,
            'fecha' => DateTimeImmutable::createFromInterface($this->issuedOn)->format('Y-m-d'),
            'cuit' => (int) $this->issuerCuit,
            'ptoVta' => $this->pointOfSale,
            'tipoCmp' => $this->voucherType,
            'nroCmp' => $this->number,
            'importe' => (float) $this->total,
            'moneda' => $this->currency,
            'ctz' => (float) $this->exchangeRate,
        ];

        if ($this->documentType !== null
            && $this->documentType !== DocumentType::ConsumidorFinal
            && $this->documentNumber !== null) {
            $payload['tipoDocRec'] = $this->documentType->value;
            $payload['nroDocRec'] = (int) $this->documentNumber;
        }

        $payload['tipoCodAut'] = 'E';
        $payload['codAut'] = (int) $this->cae;

        return $payload;
    }

    /**
     * The URL the QR encodes: the base (ARCA's by default) plus the base64 of
     * the JSON payload, exactly as RG 4892 defines it.
     */
    public function url(string $baseUrl = self::DEFAULT_BASE_URL): string
    {
        return $baseUrl.'?p='.base64_encode((string) json_encode($this->toArray()));
    }
}
