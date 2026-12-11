<?php

namespace Ceneka\Arca\Wsaa;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The access ticket WSAA issued, with its validity window.
 */
final readonly class IssuedTicket
{
    public function __construct(
        public string $token,
        public string $sign,
        public DateTimeImmutable $generatedAt,
        public DateTimeImmutable $expiresAt,
    ) {}

    public static function fromXml(string $xml): self
    {
        $response = simplexml_load_string($xml);

        if ($response === false || ! isset($response->credentials->token, $response->header->expirationTime)) {
            throw new \UnexpectedValueException('WSAA returned an unreadable ticket.');
        }

        return new self(
            (string) $response->credentials->token,
            (string) $response->credentials->sign,
            new DateTimeImmutable((string) $response->header->generationTime),
            new DateTimeImmutable((string) $response->header->expirationTime),
        );
    }

    /**
     * A ticket is usable until shortly before it expires, so a call never
     * starts with a ticket that dies in flight.
     */
    public function isUsable(DateTimeInterface $now, int $marginMinutes): bool
    {
        $threshold = DateTimeImmutable::createFromInterface($now)
            ->add(new DateInterval("PT{$marginMinutes}M"));

        return $this->expiresAt > $threshold;
    }

    public function isExpired(?DateTimeInterface $now = null): bool
    {
        return $this->expiresAt <= ($now ?? new DateTimeImmutable());
    }

    /**
     * @return array{token: string, sign: string, generated_at: string, expires_at: string}
     */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'sign' => $this->sign,
            'generated_at' => $this->generatedAt->format('c'),
            'expires_at' => $this->expiresAt->format('c'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        if (! isset($data['token'], $data['sign'], $data['generated_at'], $data['expires_at'])) {
            return null;
        }

        try {
            return new self(
                (string) $data['token'],
                (string) $data['sign'],
                new DateTimeImmutable((string) $data['generated_at']),
                new DateTimeImmutable((string) $data['expires_at']),
            );
        } catch (\Exception) {
            return null;
        }
    }
}
