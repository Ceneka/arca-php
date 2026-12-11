<?php

namespace Ceneka\Arca;

/**
 * ARCA (ex-AFIP) serves every web service from two environments.
 *
 * The production and testing hosts are still the afip.gov.ar ones on purpose:
 * the arca.gob.ar names resolve but present the certificates of the old hosts,
 * so TLS verification fails there. Keep them unless ARCA announces a change.
 */
enum Environment: string
{
    case Testing = 'testing';
    case Production = 'production';

    /**
     * WSAA (loginCms): issues the access tickets every other service needs.
     */
    public function wsaaUrl(): string
    {
        return match ($this) {
            self::Testing => 'https://wsaahomo.afip.gov.ar/ws/services/LoginCms',
            self::Production => 'https://wsaa.afip.gov.ar/ws/services/LoginCms',
        };
    }

    /**
     * WSFEv1: voucher authorization and queries.
     */
    public function wsfeUrl(): string
    {
        return match ($this) {
            self::Testing => 'https://wswhomo.afip.gov.ar/wsfev1/service.asmx',
            self::Production => 'https://servicios1.afip.gov.ar/wsfev1/service.asmx',
        };
    }

    /**
     * Padrón A5 (ws_sr_constancia_inscripcion): the constancia de inscripción.
     */
    public function padronUrl(): string
    {
        return match ($this) {
            self::Testing => 'https://awshomo.afip.gov.ar/sr-padron/webservices/personaServiceA5',
            self::Production => 'https://aws.afip.gov.ar/sr-padron/webservices/personaServiceA5',
        };
    }

    /**
     * Padrón A13 (ws_sr_padron_a13): the persona that completes a constancia.
     */
    public function padronA13Url(): string
    {
        return match ($this) {
            self::Testing => 'https://awshomo.afip.gov.ar/sr-padron/webservices/personaServiceA13',
            self::Production => 'https://aws.afip.gov.ar/sr-padron/webservices/personaServiceA13',
        };
    }
}
