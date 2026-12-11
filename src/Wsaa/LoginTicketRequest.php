<?php

namespace Ceneka\Arca\Wsaa;

use DateTimeInterface;

/**
 * Builds and signs the TRA (loginTicketRequest) that WSAA's loginCms takes.
 */
final class LoginTicketRequest
{
    /**
     * Source and destination are left out on purpose: ARCA recommends it so
     * a change in certificate DNs does not break authentication.
     *
     * The window is five minutes before and ten minutes after the request
     * time, as ARCA requires clock skew tolerance.
     */
    public static function xml(string $service, ?DateTimeInterface $now = null): string
    {
        $time = self::immutable($now ?? new \DateTimeImmutable());

        $generation = $time->sub(new \DateInterval('PT5M'))->format('c');
        $expiration = $time->add(new \DateInterval('PT10M'))->format('c');

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<loginTicketRequest version="1.0">'
            .'<header>'
            ."<uniqueId>{$time->getTimestamp()}</uniqueId>"
            ."<generationTime>{$generation}</generationTime>"
            ."<expirationTime>{$expiration}</expirationTime>"
            .'</header>'
            .'<service>'.htmlspecialchars($service, ENT_XML1).'</service>'
            .'</loginTicketRequest>';
    }

    /**
     * Sign the TRA as an attached CMS and return its base64 body, which is
     * what loginCms expects in "in0".
     */
    public static function sign(string $xml, string $certificate, string $privateKey): string
    {
        $input = tempnam(sys_get_temp_dir(), 'tra');
        $output = tempnam(sys_get_temp_dir(), 'cms');

        if ($input === false || $output === false) {
            throw new \RuntimeException('Could not create the temporary files to sign the login request.');
        }

        try {
            file_put_contents($input, $xml);

            if (! @openssl_pkcs7_sign($input, $output, $certificate, $privateKey, [], 0)) {
                throw new \RuntimeException('Could not sign the login request: '.self::opensslErrors());
            }

            $smime = str_replace("\r\n", "\n", (string) file_get_contents($output));
            $parts = explode("\n\n", $smime, 2);

            if (count($parts) !== 2) {
                throw new \RuntimeException('Unexpected S/MIME output while signing the login request.');
            }

            return (string) preg_replace('/\s+/', '', $parts[1]);
        } finally {
            @unlink($input);
            @unlink($output);
        }
    }

    private static function immutable(DateTimeInterface $time): \DateTimeImmutable
    {
        return $time instanceof \DateTimeImmutable ? $time : \DateTimeImmutable::createFromInterface($time);
    }

    private static function opensslErrors(): string
    {
        $errors = [];

        while ($error = openssl_error_string()) {
            $errors[] = $error;
        }

        return implode('; ', $errors) ?: 'unknown OpenSSL error';
    }
}
