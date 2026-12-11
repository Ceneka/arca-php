<?php

namespace Ceneka\Arca\Contracts;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Recording\CallRecord;

/**
 * Keeps evidence of every SOAP exchange. The request and response in the
 * record are already redacted; implementations only persist them.
 *
 * The gateways swallow any failure of a recorder, so an implementation may
 * throw (for example when its storage is down) without breaking the ARCA
 * call itself.
 */
interface CallRecorder
{
    public function record(CallContext $context, CallRecord $record): void;
}
