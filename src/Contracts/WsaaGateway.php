<?php

namespace Ceneka\Arca\Contracts;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Wsaa\IssuedTicket;

/**
 * WSAA: exchanges a signed login ticket request for an access ticket.
 */
interface WsaaGateway
{
    /**
     * @throws ArcaAuthenticationException
     * @throws ArcaTransportException
     */
    public function login(CallContext $context, string $certificate, string $privateKey, string $service): IssuedTicket;
}
