<?php

declare(strict_types=1);

namespace Djot\Util;

/**
 * Picks the fence of a div that is written around existing Djot.
 *
 * @internal
 */
final class DivFence
{
    /**
     * A closing fence ends every open div with a fence of its length or less, so the outer one must be longer.
     *
     * @param string $content Djot inside the div
     * @param int $length Length to use if it is safe
     * @param bool $isLast Whether nothing but closing fences follows the div. The inner fence may then end both.
     */
    public static function around(string $content, int $length, bool $isLast = false): string
    {
        if ($isLast) {
            $content = rtrim($content, ": \t\n");
        }
        preg_match_all('/^[ \t]*(:{3,})[ \t]*$/m', $content, $closers);
        foreach ($closers[1] as $closer) {
            $length = max($length, strlen($closer) + 1);
        }

        return str_repeat(':', $length);
    }
}
