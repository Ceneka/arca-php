<?php

namespace Ceneka\Arca\Recording;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\CallRecorder;

/**
 * Keeps every exchange in memory; useful in tests and to inspect what a real
 * call sent without wiring a database.
 */
final class InMemoryCallRecorder implements CallRecorder
{
    /** @var list<array{context: CallContext, record: CallRecord}> */
    private array $calls = [];

    public function record(CallContext $context, CallRecord $record): void
    {
        $this->calls[] = ['context' => $context, 'record' => $record];
    }

    /**
     * @return list<array{context: CallContext, record: CallRecord}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * @return list<CallRecord>
     */
    public function records(): array
    {
        return array_map(static fn (array $call): CallRecord => $call['record'], $this->calls);
    }

    public function last(): ?CallRecord
    {
        return $this->calls === [] ? null : $this->calls[array_key_last($this->calls)]['record'];
    }

    public function count(): int
    {
        return count($this->calls);
    }

    public function clear(): void
    {
        $this->calls = [];
    }
}
