<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 How an import's results name a picture an old script saved: safe to show and
 short. Old scripts can save a full server path, or a web address with a user name,
 a password or a token in it, and an import's report can be downloaded and shared.
 Only the label changes: matching, copying and downloading still use the saved
 value itself.
*/

declare(strict_types=1);

namespace Luster\Import;

final class PictureLabel
{
    /**
     * Scheme (optional), then "//", the authority (everything up to the first "/", "?"
     * or "#"), then the path (up to "?" or "#"). Whatever follows is the query and the
     * fragment, which are never shown.
     */
    private const ADDRESS = '~^(?:(?<scheme>[a-z][a-z0-9+.-]*):)?//(?<authority>[^/?#]*)(?<path>[^?#]*)~i';

    /**
     * Schemes that make a value an address even with no slash after the colon
     * ("https:user@host"). Any other "name:" only counts when a slash follows it,
     * so a file called "moon:2.png" stays a file name.
     */
    private const SCHEMES = ['http', 'https', 'ftp', 'ftps', 'file', 'data'];

    /** A host Luster shows: a name or IPv4 address, or an [IPv6] address. */
    private const HOST = '~^(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:.]+\])$~i';

    /**
     * - A web address keeps only its scheme, host, port and path: no user name,
     *   password, query or fragment ("https://example.com/images/moon.png"), and a
     *   path that climbs with ".." is just its file name ("https://example.com/…/moon.png").
     *   One whose host Luster can't read is "a web address" and its file name.
     * - A full server path (Unix, Windows or a network share), any file:// address, or
     *   a path that climbs out with "..", is just its file name: "…/moon.png". The
     *   folders above it are the old server's, never shown.
     * - Anything else is the relative path or name the script saved, as it is.
     *
     * It isn't cut: a code's label has to name its exact file, even a long one.
     */
    public static function of(string $stored): string
    {
        $stored  = trim($stored);
        $slashed = str_replace('\\', '/', $stored);

        if (preg_match('~^[A-Za-z]:/~', $slashed) === 1 || str_starts_with($stored, '\\\\')) {
            // A Windows drive ("C:/...", even "C://..."), or a network share ("\\server\...").
            $label = self::fileName($slashed);
        } elseif (preg_match(self::ADDRESS, $slashed, $m) === 1) {
            // A web address, backslashes and all.
            $label = self::address(strtolower($m['scheme'] ?? ''), $m['authority'], $m['path'], str_starts_with($slashed, '//'));
        } elseif (preg_match('~^(?<scheme>[a-z][a-z0-9+.-]+):(?<rest>.*)$~is', $slashed, $m) === 1
            && (str_starts_with($m['rest'], '/') || in_array(strtolower($m['scheme']), self::SCHEMES, true))) {
            // A scheme without "//" ("file:/home/...", "https:/user:pass@..."): never shown as it is.
            $label = self::oddAddress(strtolower($m['scheme']), $m['rest']);
        } elseif (str_starts_with($slashed, '/') || self::climbs($slashed)) {
            $label = self::fileName($slashed);
        } else {
            $label = $stored;
        }

        return $label;
    }

    /** A web address's label, from its parts. */
    private static function address(string $scheme, string $authority, string $path, bool $relative): string
    {
        // file:// names a file on a server, whatever host it gives.
        if ($scheme === 'file') {
            return self::fileName($path);
        }

        // The user name and password come before the last "@".
        $at       = strrpos($authority, '@');
        $hostPort = $at === false ? $authority : substr($authority, $at + 1);
        $host     = $hostPort;
        $port     = '';
        if (preg_match('~^(?<host>.*?)(?::(?<port>\d*))?$~', $hostPort, $hp) === 1 && !str_starts_with($hostPort, '[')) {
            $host = $hp['host'];
            $port = $hp['port'] ?? '';
        } elseif (preg_match('~^(?<host>\[[^\]]*\])(?::(?<port>\d*))?$~', $hostPort, $hp) === 1) {
            $host = $hp['host'];
            $port = $hp['port'] ?? '';
        }
        $portOk = $port === '' || (strlen($port) <= 5 && (int) $port >= 1 && (int) $port <= 65535);

        if ($host === '' || preg_match(self::HOST, $host) !== 1 || !$portOk) {
            return 'a web address, ' . self::fileName($path === '' ? '/' : $path);
        }

        $start = ($relative ? '' : ($scheme !== '' ? $scheme : 'http') . ':') . '//' . strtolower($host) . ($port !== '' ? ':' . $port : '');

        return $start . (self::climbs($path) ? '/' . self::fileName($path) : $path);
    }

    /**
     * A value with a scheme but no "//": a file: one is just its file name; a data:
     * one says so; any other is "a web address" and, when there's a path after its
     * host, that path's file name. Nothing before the path is ever shown, so a user
     * name, a password or a host written oddly can't come through.
     */
    private static function oddAddress(string $scheme, string $rest): string
    {
        $path = (string) preg_replace('~[?#].*$~s', '', $rest);
        if ($scheme === 'file') {
            return self::fileName($path);
        }
        if ($scheme === 'data') {
            return 'a data: address';
        }

        $afterHost = strpos(ltrim($path, '/'), '/');
        $name      = $afterHost === false ? '' : basename(rtrim(substr(ltrim($path, '/'), $afterHost + 1), '/'));

        return 'a web address, ' . ($name === '' || str_contains($name, '@') ? '…' : '…/' . $name);
    }

    /** Whether a path has a ".." segment in it. */
    private static function climbs(string $path): bool
    {
        return preg_match('~(^|/)\.\.(/|$)~', $path) === 1;
    }

    /** Just the file name: "…/moon.png", or "…" when there's none. */
    private static function fileName(string $path): string
    {
        $name = basename(rtrim($path, '/'));

        return $name === '' || $name === '.' || $name === '..' ? '…' : '…/' . $name;
    }
}
