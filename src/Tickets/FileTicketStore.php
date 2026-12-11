<?php

namespace Ceneka\Arca\Tickets;

use Ceneka\Arca\Wsaa\IssuedTicket;
use RuntimeException;

/**
 * One file per identity and service, written atomically with mode 0600.
 *
 * The files hold the WSAA token and sign: they are as sensitive as the private
 * key. Point the directory to a path only the application user can read (the
 * store creates it with mode 0700) and include it in the backups that already
 * hold the certificate.
 */
final class FileTicketStore implements TicketStore
{
    public function __construct(private readonly string $directory) {}

    public function get(string $identity, string $service): ?IssuedTicket
    {
        $file = $this->path($identity, $service);

        if (! is_file($file)) {
            return null;
        }

        $contents = @file_get_contents($file);

        if ($contents === false || $contents === '') {
            return null;
        }

        $data = json_decode($contents, true);

        return is_array($data) ? IssuedTicket::fromArray($data) : null;
    }

    public function put(string $identity, string $service, IssuedTicket $ticket): void
    {
        $this->ensureDirectory();

        $file = $this->path($identity, $service);
        $temporary = $file.'.'.bin2hex(random_bytes(8)).'.tmp';
        $contents = json_encode([
            'identity' => $identity,
            'service' => $service,
            ...$ticket->toArray(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($contents === false || @file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException("Could not write the ARCA ticket to [{$temporary}].");
        }

        @chmod($temporary, 0600);

        if (! @rename($temporary, $file)) {
            @unlink($temporary);

            throw new RuntimeException("Could not move the ARCA ticket to [{$file}].");
        }

        @chmod($file, 0600);
    }

    public function forget(string $identity, string $service): void
    {
        @unlink($this->path($identity, $service));
    }

    private function path(string $identity, string $service): string
    {
        // The identity and the service may contain path separators or any
        // other character; the file name is their hash.
        return rtrim($this->directory, '/').'/'.hash('sha256', $identity."\0".$service).'.json';
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException("Could not create the ARCA ticket directory [{$this->directory}].");
        }
    }
}
