<?php

namespace App\Support\Mail\Imap;

use RuntimeException;

/**
 * A mail server problem. $reason says what kind, so screens can say something useful:
 *   unreachable  the server could not be reached (name, port, firewall)
 *   tls          the secure connection failed (certificate, wrong encryption setting)
 *   auth         the address or password was refused
 *   timeout      the server stopped answering
 *   protocol     the server answered something we could not read
 *   command      the server refused a command (NO/BAD); $serverText has its words
 * Messages never contain the password.
 */
class ImapException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason = 'command',
        public readonly ?string $serverText = null,
    ) {
        parent::__construct($message);
    }

    public static function unreachable(string $host, int $port, string $detail): self
    {
        return new self("Could not reach {$host}:{$port} ({$detail}).", 'unreachable');
    }

    public static function tls(string $host, string $detail = ''): self
    {
        return new self("The secure connection to {$host} failed" . ($detail !== '' ? " ({$detail})" : '') . '.', 'tls');
    }

    public static function auth(?string $serverText = null): self
    {
        return new self('The mail server refused the address or password.', 'auth', $serverText);
    }

    /** Its answer to a sign-in is about itself ("[UNAVAILABLE] Temporary authentication failure"), not about the password */
    public static function isTemporary(string $serverText): bool
    {
        return (bool) preg_match('/\[(UNAVAILABLE|INUSE|LIMIT|SERVERBUG)\]|temporar|internal (error|authentication failure)/i', $serverText);
    }

    public static function timeout(string $host): self
    {
        return new self("{$host} stopped answering.", 'timeout');
    }

    public static function protocol(string $detail): self
    {
        return new self("Unexpected answer from the mail server: {$detail}", 'protocol');
    }

    public static function command(string $command, string $status, string $serverText): self
    {
        return new self("The mail server answered {$status} to {$command}: {$serverText}", 'command', $serverText);
    }
}
