<?php

namespace Ceneka\Arca;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * What a certificate says, in the shape the onboarding flow needs.
 */
final readonly class CertificateInfo
{
    /**
     * @param  array<string, string>  $subject  the DN as OpenSSL parses it
     */
    public function __construct(
        public array $subject,
        public ?string $serialNumber,
        public ?string $cuit,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $expiresAt,
    ) {}

    public function commonName(): ?string
    {
        return $this->subject['commonName'] ?? $this->subject['CN'] ?? null;
    }

    /**
     * The subject as one line, e.g. "C=AR, O=ACME, CN=acme, serialNumber=CUIT 30712345671".
     */
    public function subjectName(): string
    {
        $parts = [];

        foreach ($this->subject as $key => $value) {
            $parts[] = "{$key}={$value}";
        }

        return implode(', ', $parts);
    }

    public function isExpired(?DateTimeInterface $now = null): bool
    {
        return $this->expiresAt <= ($now ?? new DateTimeImmutable());
    }
}
