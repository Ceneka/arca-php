<?php

namespace Ceneka\Arca\Contracts;

use Ceneka\Arca\CallContext;
use Ceneka\Arca\Credentials;
use Ceneka\Arca\Exceptions\ArcaAuthenticationException;
use Ceneka\Arca\Exceptions\ArcaServiceException;
use Ceneka\Arca\Exceptions\ArcaTransportException;
use Ceneka\Arca\Padron\Taxpayer;

/**
 * The taxpayer lookups of the padrón:
 *  - getPersona: the constancia de inscripción (ws_sr_constancia_inscripcion,
 *    getPersona_v2), with name, address and tax registrations.
 *  - getPersonaA13: the persona (ws_sr_padron_a13, getPersona), with name,
 *    address and key status, used when the constancia is incomplete.
 *
 * Both return null when ARCA has no person with that CUIT. They throw
 * ArcaAuthenticationException when the certificate is not authorized for the
 * service, ArcaServiceException for business errors and
 * ArcaTransportException when the call does not complete.
 */
interface PadronGateway
{
    /**
     * @throws ArcaAuthenticationException
     * @throws ArcaServiceException
     * @throws ArcaTransportException
     */
    public function getPersona(CallContext $context, Credentials $credentials, string $cuit): ?Taxpayer;

    /**
     * @throws ArcaAuthenticationException
     * @throws ArcaServiceException
     * @throws ArcaTransportException
     */
    public function getPersonaA13(CallContext $context, Credentials $credentials, string $cuit): ?Taxpayer;
}
