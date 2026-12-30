<?php

declare(strict_types=1);

namespace Djot\Converter;

use Djot\Parser\Utility\AttributeParser;

/**
 * Braced inline markup such as `{-text-}`, written so that no Djot reader takes it for attributes.
 *
 * @internal
 */
final class BracedMarkup
{
    /**
     * `{-debug=true-}` alone on a line is an attribute block, `{-debug\=true-}` is a deletion.
     *
     * @param string $markup
     * @param string|null $text $markup as it reads later, when it still has placeholders
     */
    public static function escape(string $markup, ?string $text = null): string
    {
        $text ??= $markup;
        // With the space, isValid() answers for other readers: it takes no `-a=b-` for attributes itself.
        if (preg_match('/^\{[-_][\w:-]*=/', $text) !== 1 || !AttributeParser::isValid(substr($text, 1, -1) . ' ')) {
            return $markup;
        }
        $at = (int)strpos($markup, '=');

        return substr($markup, 0, $at) . '\\' . substr($markup, $at);
    }
}
