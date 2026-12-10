<?php

namespace ClarionApp\ProjectPortfolio\Git;

use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;

/**
 * Which remote addresses a pull fetches from, their redaction and the
 * back-off key.
 *
 * The address classified is the effective one (`ls-remote --get-url`,
 * after git's own rewrites). Accepted:
 * - `https://`, `http://`, `ssh://`, `git://` with a host (and user) that
 *   does not start with `-`;
 * - scp-like `[user@]host:path`, with no `/` before the `:`, no `::`, and a
 *   host (and user) that does not start with `-`;
 * - an absolute path or `file://` address whose real path lies inside the
 *   allowed roots.
 *
 * Anything else is unsupported: remote helpers (`ext::`, `fd::`,
 * `<helper>::<address>`), other schemes, relative paths, local paths
 * outside the roots (directly or through a link).
 */
final class RemoteAddress
{
    public const HTTPS = 'https';

    public const HTTP = 'http';

    public const SSH = 'ssh';

    public const GIT = 'git';

    public const SCP = 'scp';

    public const LOCAL = 'local';

    private const NETWORK_SCHEMES = ['https', 'http', 'ssh', 'git'];

    /** The address kind (`https`, `http`, `ssh`, `git`, `scp`, `local`), or null when unsupported. */
    public static function classify(string $address): ?string
    {
        if ($address === '' || preg_match('/[\x00-\x1F\x7F]/', $address) === 1) {
            return null;
        }

        // `<transport>::<address>`: a remote helper, whatever follows.
        if (preg_match('/^[A-Za-z0-9+._-]*::/', $address) === 1) {
            return null;
        }

        if (preg_match('#^([A-Za-z][A-Za-z0-9+.-]*)://(.*)$#s', $address, $m) === 1) {
            $scheme = strtolower($m[1]);
            $rest = $m[2];

            if ($scheme === 'file') {
                return self::insideRoots($rest) ? self::LOCAL : null;
            }
            if (! in_array($scheme, self::NETWORK_SCHEMES, true)) {
                return null;
            }

            $authority = (string) preg_replace('#[/?\#].*$#s', '', $rest);
            if (! self::safeAuthority($authority)) {
                return null;
            }

            return $scheme;
        }

        if (str_starts_with($address, '/')) {
            return self::insideRoots($address) ? self::LOCAL : null;
        }

        // scp-like: `[user@]host:path`, no `/` before the first `:`.
        $colon = strpos($address, ':');
        if ($colon === false) {
            return null; // a relative path
        }
        $authority = substr($address, 0, $colon);
        $path = substr($address, $colon + 1);
        if (str_contains($authority, '/') || $path === '' || str_starts_with($path, ':')) {
            return null;
        }

        return self::safeAuthority($authority) ? self::SCP : null;
    }

    /** The address without URL userinfo, scp user or query string. */
    public static function redact(string $address): string
    {
        return self::redactText($address);
    }

    /**
     * Every address in $text without its userinfo, its scp user and its
     * query string. Shared with the redaction of git's own text.
     */
    public static function redactText(string $text): string
    {
        // URL userinfo: `scheme://user[:password]@` becomes `scheme://`.
        $text = (string) preg_replace('#\b([A-Za-z][A-Za-z0-9+.-]*://)[^/@\s\'"]*@#', '$1', $text);

        // URL query string (up to the end of the address).
        $text = (string) preg_replace('#(\b[A-Za-z][A-Za-z0-9+.-]*://[^\s\'"?]*)\?[^\s\'"]*#', '$1', $text);

        // The user of an scp-like address: `user@host:` becomes `host:`.
        $text = (string) preg_replace('#(^|[\s\'"(<])[^\s\'"@/:<>()]+@([^\s\'"@/:<>()]+:)#', '$1$2', $text);

        return $text;
    }

    /** SHA-256 of `name NUL redacted address`: no secret, equal for addresses that differ only in credentials. */
    public static function remoteKey(string $name, string $address): string
    {
        return hash('sha256', $name."\0".self::redact($address));
    }

    /** Whether the address needs the ssh program. */
    public static function usesSsh(string $kind): bool
    {
        return $kind === self::SSH || $kind === self::SCP;
    }

    // ------------------------------------------------------------------

    /** `[user@]host[:port]`: a host is present, and neither the user nor the host starts with `-`. */
    private static function safeAuthority(string $authority): bool
    {
        $at = strrpos($authority, '@');
        $user = $at === false ? null : substr($authority, 0, $at);
        $host = $at === false ? $authority : substr($authority, $at + 1);

        if ($host === '' || str_starts_with($host, '-')) {
            return false;
        }
        if ($user !== null && ($user === '' || str_starts_with($user, '-'))) {
            return false;
        }

        return preg_match('/[\s\x00-\x1F\x7F]/', $authority) !== 1;
    }

    private static function insideRoots(string $path): bool
    {
        if (! str_starts_with($path, '/')) {
            return false;
        }
        $real = realpath($path);

        return $real !== false && AllowedRoots::contains($real);
    }
}
