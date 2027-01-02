<?php

declare(strict_types=1);

namespace Djot\Converter;

/**
 * The destination of an inline link or image.
 *
 * @internal
 */
final class LinkDestination
{
    /**
     * `(destination)` that reads back as the given URL: backslashes and backticks
     * are escaped, and so are parentheses that do not pair up, which would end the
     * destination early or keep it open.
     */
    public static function format(string $url): string
    {
        $url = str_replace("\n", '', $url);
        // Balanced parentheses stay as they are; otherwise all are escaped, which
        // needs no per-paren bookkeeping on long destinations.
        $depth = 0;
        $length = strlen($url);
        for ($i = strcspn($url, '()'); $i < $length; $i += 1 + strcspn($url, '()', $i + 1)) {
            $depth += $url[$i] === '(' ? 1 : -1;
            if ($depth < 0) {
                break;
            }
        }
        $map = ['\\' => '\\\\', '`' => '\\`'];
        if ($depth !== 0) {
            $map += ['(' => '\\(', ')' => '\\)'];
        }

        return '(' . strtr($url, $map) . ')';
    }
}
