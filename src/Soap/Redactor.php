<?php

namespace Ceneka\Arca\Soap;

/**
 * Removes the credentials from a SOAP request or response before it is
 * recorded:
 *
 *  - Token and Sign in the payload (WSFE uses <ar:Token>, the padrón WSDLs
 *    spell them lower case).
 *  - The WSAA answer, which carries the ticket as escaped XML inside
 *    loginCmsReturn.
 *  - The signed CMS of a WSAA request, which is not useful to keep.
 */
final class Redactor
{
    public function redact(?string $xml): ?string
    {
        if ($xml === null) {
            return null;
        }

        $redacted = preg_replace('#<((?:\w+:)?(?:Token|Sign))>.*?</\1>#si', '<$1>[redacted]</$1>', $xml) ?? $xml;

        $redacted = preg_replace('#&lt;(token|sign)&gt;.*?&lt;/\1&gt;#s', '&lt;$1&gt;[redacted]&lt;/$1&gt;', $redacted) ?? $redacted;

        return preg_replace('#<((?:\w+:)?in0)>.*?</\1>#s', '<$1>[cms omitted]</$1>', $redacted) ?? $redacted;
    }
}
