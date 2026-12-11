<?php

namespace Ceneka\Arca\Tests\Support;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\CallRecorder;
use Ceneka\Arca\Recording\CallRecord;

/**
 * A recorder that fails, to prove a broken recorder never breaks a call.
 */
final class ThrowingCallRecorder implements CallRecorder
{
    public bool $called = false;

    public function record(CallContext $context, CallRecord $record): void
    {
        $this->called = true;

        throw new \RuntimeException('The recorder storage is down.');
    }
}
