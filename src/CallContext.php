<?php

namespace Ceneka\Arca;

/**
 * Which environment a call goes to, plus opaque metadata for the call
 * recorder (the host application puts its own ids there, for example the
 * issuer and the document).
 */
final readonly class CallContext
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public Environment $environment,
        public array $metadata = [],
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function withMetadata(array $metadata): self
    {
        return new self($this->environment, [...$this->metadata, ...$metadata]);
    }
}
