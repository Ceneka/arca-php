<?php

namespace Ceneka\Arca\Exceptions;

/**
 * The call did not complete: connection error, timeout, TLS failure or a
 * SOAP fault from ARCA's infrastructure.
 *
 * For FECAESolicitar the outcome is unknown: ARCA may have authorized the
 * voucher. Reconcile with a FECompConsultar; never resend blindly.
 */
class ArcaTransportException extends ArcaException {}
