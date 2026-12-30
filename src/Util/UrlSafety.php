<?php

declare(strict_types=1);

namespace Djot\Util;

/**
 * Always-on URL scheme hardening shared by every renderer.
 *
 * A link destination or image source whose (normalized) scheme is on the
 * dangerous denylist (`javascript`, `vbscript`, `data`, `file`) is neutralized
 * regardless of safe mode or output format - there is no legitimate reason to
 * emit such a URL from untrusted markup, and a non-HTML export (Markdown, plain
 * text) carries it to wherever it is rendered next. Scheme detection strips C0
 * controls + spaces first to defeat `java\tscript:` style evasion.
 */
final class UrlSafety
{
    /**
     * @var array<string>
     */
    public const DANGEROUS_SCHEMES = ['javascript', 'vbscript', 'data', 'file'];

    /**
     * True when the URL carries a dangerous denylist scheme. Scheme-less and
     * relative URLs, and every non-denylist scheme, return false.
     */
    public static function hasDangerousScheme(string $url): bool
    {
        // DEL and C1 count too: the text renderers strip them after this check.
        $probe = (string)preg_replace('/(?:[\x00-\x20\x7F]|\xC2[\x80-\x9F])+/', '', $url);
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $probe, $m) === 1) {
            return in_array(strtolower($m[1]), self::DANGEROUS_SCHEMES, true);
        }

        return false;
    }

    /**
     * Blank a URL that carries a dangerous scheme; otherwise return it unchanged.
     */
    public static function sanitize(string $url): string
    {
        return self::hasDangerousScheme($url) ? '' : $url;
    }

    /**
     * The URL as a browser reads it: without control characters, and with every
     * way to write the slashes before the host of a web URL turned into `//`.
     */
    public static function normalize(string $url): string
    {
        $url = (string)preg_replace('/(?:[\x00-\x1F\x7F]|\xC2[\x80-\x9F])+/', '', $url);
        $url = trim($url, ' ');

        $scheme = preg_match('/^(?:https?|ftp|wss?):/i', $url, $match) === 1 ? strtolower($match[0]) : '';
        if ($scheme === '' && preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $url) === 1) {
            return $url;
        }

        $rest = substr($url, strlen($scheme));
        $end = strcspn($rest, '?#');
        $rest = str_replace('\\', '/', substr($rest, 0, $end)) . substr($rest, $end);
        if ($scheme !== '' || str_starts_with($rest, '//')) {
            $rest = '//' . ltrim($rest, '/');
        }

        return $scheme . $rest;
    }

    /**
     * The host of an absolute or protocol-relative URL, null for any other URL.
     */
    public static function host(string $url): ?string
    {
        if (preg_match('~^(?:[a-zA-Z][a-zA-Z0-9+.-]*:)?//([^/?#]*)~', self::normalize($url), $match) !== 1) {
            return null;
        }

        $authority = $match[1];
        $at = strrpos($authority, '@');
        $host = $at === false ? $authority : substr($authority, $at + 1);

        return self::normalizeHost((string)preg_replace('/:\d*\z/', '', $host));
    }

    /**
     * One spelling for all names a browser takes for the same host.
     */
    public static function normalizeHost(string $host): string
    {
        $host = rawurldecode($host);
        if (preg_match('/[^\x00-\x7F]/', $host) === 1 && preg_match('//u', $host) === 1) {
            // Works without ext-intl: full-width letters, other full stops, invisible characters.
            $host = (string)preg_replace_callback(
                '/[\x{FF01}-\x{FF5E}]/u',
                static fn (array $match): string => chr((((ord($match[0][1]) & 0x03) << 6 | (ord($match[0][2]) & 0x3F)) + 0x20) & 0x7F),
                $host,
            );
            $host = (string)preg_replace(['/[\x{3002}\x{FF61}]/u', '/[\x{AD}\x{200B}\x{2060}\x{FEFF}]/u'], ['.', ''], $host);
            if (function_exists('idn_to_ascii')) {
                $host = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII) ?: $host;
            }
        }
        $host = strtolower($host);

        return str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
    }
}
