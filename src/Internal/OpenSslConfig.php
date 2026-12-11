<?php

namespace Ceneka\Arca\Internal;

/**
 * The OpenSSL configuration file to fall back to when the build's default one
 * is unusable.
 *
 * Some locally built PHP binaries compile an OpenSSL configuration path that
 * does not exist; without a configuration, OpenSSL refuses to generate keys,
 * export them and sign CSRs. The operations retry with this path only after
 * the default fails, so normal installations never use it.
 *
 * @internal
 */
final class OpenSslConfig
{
    private const CANDIDATES = [
        '/etc/ssl/openssl.cnf',
        '/usr/local/etc/openssl/openssl.cnf',
        '/usr/local/etc/openssl@3/openssl.cnf',
        '/opt/homebrew/etc/openssl@3/openssl.cnf',
        '/usr/lib/ssl/openssl.cnf',
    ];

    private static ?string $path = null;

    private static bool $resolved = false;

    public static function path(): ?string
    {
        if (self::$resolved) {
            return self::$path;
        }

        self::$resolved = true;

        foreach (self::CANDIDATES as $candidate) {
            if (is_file($candidate)) {
                self::$path = $candidate;

                break;
            }
        }

        return self::$path;
    }
}
