<?php

namespace Ceneka\Arca\Recording;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Contracts\CallRecorder;

/**
 * The default recorder: keeps nothing.
 */
final class NullCallRecorder implements CallRecorder
{
    public function record(CallContext $context, CallRecord $record): void {}
}
