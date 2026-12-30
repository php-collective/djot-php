<?php

declare(strict_types=1);

namespace Djot\Parser\Utility;

use Djot\Node\Node;
use Djot\Util\StringUtil;

/**
 * Shared utility for parsing djot attribute strings.
 *
 * Handles parsing of attribute syntax: {.class #id key="value" boolean}
 */
class AttributeParser
{
    /**
     * Characters of keys, classes and bare values (ASCII only, as in djot.js).
     *
     * @var string
     */
    private const KEY_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_:-';

    /**
     * The whitespace of whitespaceLength() that is not ASCII, for a pattern without the `u` modifier.
     *
     * @var string
     */
    private const UNICODE_SPACE = '\xC2\xA0|\xE1\x9A\x80|\xE2\x80[\x80-\x8A\xA8\xA9\xAF]|\xE2\x81\x9F|\xE3\x80\x80|\xEF\xBB\xBF';

    /**
     * Find a closing attribute brace outside quoted values and escapes.
     */
    public static function findEnd(string $text, int $start = 0): ?int
    {
        if (strpos($text, '}', $start + 1) === false) {
            return null;
        }

        $quote = null;
        $comment = false;
        $length = strlen($text);
        for ($i = $start + 1; $i < $length; $i++) {
            $char = $text[$i];
            if ($comment) {
                if ($char === '}') {
                    return $i;
                }
                if ($char === '%') {
                    $comment = false;
                }

                continue;
            }
            if ($char === '\\') {
                $i++;

                continue;
            }
            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '%') {
                $comment = true;
            } elseif ($char === '}') {
                return $i;
            }
        }

        return null;
    }

    /**
     * Parse attribute string and return as array
     *
     * Supports:
     * - .class (class shorthand)
     * - #id (id shorthand)
     * - key="double quoted value" (with escape support)
     * - key='single quoted value' (with escape support)
     * - key=unquoted
     * - bareword (boolean attribute)
     * - % comment % or % trailing comment (stripped)
     *
     * @param string $attrStr The attribute string (contents inside {})
     *
     * @return array<string, string> Parsed attributes
     */
    public static function parse(string $attrStr): array
    {
        // Remove comments before parsing
        $attrStr = self::removeComments(StringUtil::scrubPlaceholder($attrStr));

        $attributes = [];

        // Strip quoted values and unquoted key=value pairs before matching .class and #id
        // to avoid matching dots/hashes inside attribute values like key="file.txt"
        // or partial matches from invalid unquoted values like key=foo.bar
        $strippedForShorthand = preg_replace('/(?:(?<=[\s=])|^)(?:"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\')/', '', $attrStr) ?? $attrStr;
        // Strip unquoted key=value tokens entirely (up to whitespace) to prevent
        // invalid chars like dots from being misinterpreted as .class shorthand
        $strippedForShorthand = preg_replace('/[a-zA-Z][a-zA-Z0-9_:-]*=[^\s}]+/', '', $strippedForShorthand) ?? $strippedForShorthand;

        // Parse .class
        if (preg_match_all('/\.([^\s.#=}]+)/', $strippedForShorthand, $classMatches)) {
            $attributes['class'] = implode(' ', $classMatches[1]);
        }

        // Parse #id
        if (preg_match('/#([^\s.#=}]+)/', $strippedForShorthand, $idMatch)) {
            $attributes['id'] = $idMatch[1];
        }

        // Parse key="double quoted value", key='single quoted value', or key=unquoted
        // The regex uses ([^"\\]|\\.)* to match content with escaped characters
        // Per djot spec, unquoted values may only contain: alphanumerics, underscore, colon, hyphen
        // Unquoted values must be followed by whitespace or } to be valid (not invalid chars like dots)
        // Keys can contain letters, digits, underscore, hyphen, colon (permissive like JS reference)
        $kvPattern = '/(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)="([^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+)"|'
            . '(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)=\'([^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+)\''
            . '|(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)=([a-zA-Z0-9_:-]+)(?=\s|}|$)/';

        if (preg_match_all($kvPattern, $attrStr, $kvMatches, PREG_SET_ORDER)) {
            foreach ($kvMatches as $match) {
                if (($match[1] ?? '') !== '') {
                    // key="double quoted value"
                    $attributes[$match[1]] = self::processEscapes($match[2] ?? '');
                } elseif (($match[3] ?? '') !== '') {
                    // key='single quoted value'
                    $attributes[$match[3]] = self::processEscapes($match[4] ?? '');
                } elseif (($match[5] ?? '') !== '') {
                    // key=unquoted
                    $attributes[$match[5]] = $match[6] ?? '';
                }
            }
        }

        // Parse boolean attributes (bare words like "reversed", "hidden")
        // First, strip out quoted values and key=value pairs to avoid matching words inside them
        $strippedAttr = preg_replace('/(?:(?<=\s)|^)[a-zA-Z0-9_:-]+="[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"/', '', $attrStr) ?? $attrStr;
        $strippedAttr = preg_replace("/(?:(?<=\s)|^)[a-zA-Z0-9_:-]+='[^'\\\\]*+(?:\\\\.[^'\\\\]*+)*+'/", '', $strippedAttr) ?? $strippedAttr;
        $strippedAttr = preg_replace('/(?:(?<=\s)|^)[a-zA-Z0-9_:-]+=[a-zA-Z0-9_:-]+/', '', $strippedAttr) ?? $strippedAttr;

        // Now match bare words (must not start with . or #)
        if (preg_match_all('/(?:^|\s)([a-zA-Z][a-zA-Z0-9_-]*)(?=\s|$)/', $strippedAttr, $boolMatches)) {
            foreach ($boolMatches[1] as $boolAttr) {
                $attributes[$boolAttr] = '';
            }
        }

        return $attributes;
    }

    /**
     * Check whether an attribute string is a fully valid attribute spec
     *
     * Per djot spec, identifiers, class names, keys, and unquoted values may
     * only contain ASCII alphanumerics, `_`, `:`, and `-`; an identifier may also
     * hold non-ASCII characters, as in djot.js. Any other character
     * outside a quoted value invalidates the entire spec, which then renders
     * as literal text. So does braced markup, see isBracedMarkup().
     *
     * @param string $attrStr The attribute string, exactly as it stands between the braces
     * @param bool $anyShorthandName Accept any `.class` / `#id` name parse() takes, such as `#café`
     */
    public static function isValid(string $attrStr, bool $anyShorthandName = false): bool
    {
        if (self::isBracedMarkup($attrStr)) {
            return false;
        }

        $stripped = self::removeComments($attrStr);

        $name = '[a-zA-Z0-9_:-]+';
        $shorthand = $anyShorthandName ? '[^\s.#=}]+' : $name;
        $token = '(?:'
            . '\.' . $shorthand
            . '|#' . ($anyShorthandName ? $shorthand : '(?:[a-zA-Z0-9_:-]|(?!' . self::UNICODE_SPACE . ')[\x80-\xFF])++')
            . '|' . $name . '="[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"'
            . '|' . $name . "='[^'\\\\]*+(?:\\\\.[^'\\\\]*+)*+'"
            . '|' . $name . '=' . $name
            . '|[a-zA-Z][a-zA-Z0-9_-]*'
            . ')';

        return preg_match('/^\s*+(?:' . $token . '(?:\s++' . $token . ')*+)?\s*$/', $stripped) === 1;
    }

    /**
     * Whether brace contents are a deletion or emphasis, such as `-debug=true-`, that would also read as attributes.
     *
     * djot.js takes such a line as attributes, which loses its text.
     */
    public static function isBracedMarkup(string $attrStr): bool
    {
        $first = $attrStr[0] ?? '';

        return ($first === '-' || $first === '_') && strlen($attrStr) > 1 && str_ends_with($attrStr, $first);
    }

    /**
     * Put braces around attributes so that they do not read as braced markup.
     */
    public static function wrap(string $attrStr): string
    {
        return '{' . $attrStr . (self::isBracedMarkup($attrStr) ? ' }' : '}');
    }

    /**
     * Write an id and classes, in quotes if the short form such as `#a.b` would not be read back.
     *
     * @param string $id
     * @param array<string> $classes
     *
     * @return array<string>
     */
    public static function identityParts(string $id, array $classes): array
    {
        $isShort = static fn (string $name): bool => preg_match('/^[a-zA-Z0-9_:-]+$/D', $name) === 1;
        $quote = static fn (string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
        $parts = [];
        if ($id !== '') {
            $isShortId = preg_match('/^(?:[a-zA-Z0-9_:-]|(?!' . self::UNICODE_SPACE . ')[\x80-\xFF])++$/D', $id) === 1;
            $parts[] = $isShortId ? '#' . $id : 'id=' . $quote($id);
        }
        if (array_filter($classes, $isShort) !== $classes) {
            return [...$parts, 'class=' . $quote(implode(' ', $classes))];
        }
        foreach ($classes as $class) {
            $parts[] = '.' . $class;
        }

        return $parts;
    }

    /**
     * Parse attribute string preserving source order
     *
     * @param string $attrStr The attribute string to parse
     *
     * @return array<array-key, string> Parsed attributes in source order
     */
    public static function parseOrdered(string $attrStr): array
    {
        // Remove comments before parsing
        $attrStr = self::removeComments(StringUtil::scrubPlaceholder($attrStr));

        $attributes = [];

        // Single-pass regex that matches all token types in source order.
        // Order matters: quoted values and invalid unquoted values must be matched/skipped
        // first to prevent dots/hashes inside them from being matched as .class or #id.
        $pattern = '/'
            // Group 1,2: key="double quoted value"
            . '(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)="([^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+)"|'
            // Group 3,4: key='single quoted value'
            . '(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)=\'([^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+)\'|'
            // Group 5,6: key=unquoted (must end at whitespace/}/end, not invalid chars)
            . '(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)=([a-zA-Z0-9_:-]+)(?=\s|}|$)|'
            // Skip invalid unquoted values (e.g. key=foo.bar) - consume but don't capture
            . '(?:(?<=\s)|^)[a-zA-Z0-9_:-]+=[^\s}]+|'
            // Group 7: .class shorthand
            . '\.([^\s.#=}]+)|'
            // Group 8: #id shorthand
            . '#([^\s.#=}]+)|'
            // Group 9: boolean attribute (bareword)
            . '(?:^|\s)([a-zA-Z][a-zA-Z0-9_-]*)(?=\s|}|$)'
            . '/';

        preg_match_all($pattern, $attrStr, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if (($match[1] ?? '') !== '') {
                // key="double quoted value"
                $attributes[$match[1]] = self::processEscapes($match[2] ?? '');
            } elseif (($match[3] ?? '') !== '') {
                // key='single quoted value'
                $attributes[$match[3]] = self::processEscapes($match[4] ?? '');
            } elseif (($match[5] ?? '') !== '') {
                // key=unquoted
                $attributes[$match[5]] = $match[6] ?? '';
            } elseif (($match[7] ?? '') !== '') {
                // .class shorthand - accumulate classes
                $existing = $attributes['class'] ?? '';
                $attributes['class'] = $existing !== '' ? $existing . ' ' . $match[7] : $match[7];
            } elseif (($match[8] ?? '') !== '') {
                // #id shorthand
                $attributes['id'] = $match[8];
            } elseif (($match[9] ?? '') !== '') {
                // boolean attribute
                $attributes[$match[9]] = '';
            }
        }

        return $attributes;
    }

    /**
     * Parse attribute string and merge with existing attributes
     *
     * @param array<array-key, string> $existing Existing attributes to merge with
     * @param string $attrStr The attribute string to parse
     *
     * @return array<array-key, string> Merged attributes
     */
    public static function parseAndMerge(array $existing, string $attrStr): array
    {
        $parsed = self::parseOrdered($attrStr);
        if (isset($parsed['class'], $existing['class'])) {
            $parsed['class'] = trim($existing['class'] . ' ' . $parsed['class']);
        }

        // array_replace() keeps numeric names, which array_merge() would renumber.
        return array_replace($existing, $parsed);
    }

    /**
     * Append to parser-owned attributes without copying the accumulated prefix.
     *
     * @param array<array-key, string> $existing
     * @param string $attrStr
     *
     * @return void
     */
    public static function parseAndMergeInto(array &$existing, string $attrStr): void
    {
        foreach (self::parseOrdered($attrStr) as $key => $value) {
            if ($key === 'class' && isset($existing['class'])) {
                $value = rtrim($value);
                if ($value === '') {
                    $class = $existing['class'];
                    if ($class !== '' && (str_contains(" \t\n\r\0\x0B", $class[0]) || str_contains(" \t\n\r\0\x0B", $class[strlen($class) - 1]))) {
                        $existing['class'] = trim($class);
                    }
                } else {
                    if ($existing['class'] !== '' && str_contains(" \t\n\r\0\x0B", $existing['class'][0])) {
                        $existing['class'] = ltrim($existing['class']);
                    }
                    if ($existing['class'] === '') {
                        $existing['class'] = ltrim($value);
                    } else {
                        $existing['class'] .= ' ' . $value;
                    }
                }
            } else {
                $existing[$key] = $value;
            }
        }
    }

    /**
     * Apply attributes from a string directly to a node
     *
     * Parses all attribute tokens in source order to preserve attribute ordering
     * in the rendered output (matching the reference JS implementation behavior).
     *
     * @param \Djot\Node\Node $node The node to apply attributes to
     * @param string $attrStr The attribute string to parse
     */
    public static function applyToNode(Node $node, string $attrStr): void
    {
        // Remove comments before parsing
        $attrStr = self::removeComments(StringUtil::scrubPlaceholder($attrStr));

        // Single-pass regex that matches all token types in source order.
        // Order matters: quoted values and invalid unquoted values must be matched/skipped
        // first to prevent dots/hashes inside them from being matched as .class or #id.
        // Per djot spec, unquoted values may only contain: alphanumerics, underscore, colon, hyphen
        $pattern = '/'
            // Group 1,2: key="double quoted value"
            . '(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)="([^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+)"|'
            // Group 3,4: key='single quoted value'
            . '(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)=\'([^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+)\'|'
            // Group 5,6: key=unquoted (must end at whitespace/}/end, not invalid chars)
            . '(?:(?<=\s)|^)([a-zA-Z0-9_:-]+)=([a-zA-Z0-9_:-]+)(?=\s|}|$)|'
            // Skip invalid unquoted values (e.g. key=foo.bar) - consume but don't capture
            // This prevents .bar from being matched as a class
            . '(?:(?<=\s)|^)[a-zA-Z0-9_:-]+=[^\s}]+|'
            // Group 7: .class shorthand
            . '\.([^\s.#=}]+)|'
            // Group 8: #id shorthand
            . '#([^\s.#=}]+)|'
            // Group 9: boolean attribute (bareword)
            . '(?:^|\s)([a-zA-Z][a-zA-Z0-9_-]*)(?=\s|}|$)'
            . '/';

        preg_match_all($pattern, $attrStr, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if (($match[1] ?? '') !== '') {
                // key="double quoted value"
                $node->setAttribute($match[1], self::processEscapes($match[2] ?? ''));
            } elseif (($match[3] ?? '') !== '') {
                // key='single quoted value'
                $node->setAttribute($match[3], self::processEscapes($match[4] ?? ''));
            } elseif (($match[5] ?? '') !== '') {
                // key=unquoted
                $node->setAttribute($match[5], $match[6] ?? '');
            } elseif (($match[7] ?? '') !== '') {
                // .class shorthand
                $node->addClass($match[7]);
            } elseif (($match[8] ?? '') !== '') {
                // #id shorthand
                $node->setAttribute('id', $match[8]);
            } elseif (($match[9] ?? '') !== '') {
                // boolean attribute
                $node->setAttribute($match[9], '');
            }
        }
    }

    /**
     * Process escape sequences in attribute values
     *
     * Per djot spec, backslash escapes work on ASCII punctuation characters:
     * - \\ -> \ (escaped backslash)
     * - \" -> " (escaped quote)
     * - \* -> * (escaped asterisk)
     * - etc. for all ASCII punctuation
     *
     * Backslash before alphanumeric characters is kept literal:
     * - \n -> \n (not a newline)
     * - \t -> \t (not a tab)
     * - \U -> \U (literal)
     */
    public static function processEscapes(string $value): string
    {
        $result = '';
        $length = strlen($value);
        $i = 0;

        // ASCII punctuation that can be escaped
        // Includes: !"#$%&'()*+,-./:;<=>?@[\]^_`{|}~
        $punctuation = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

        while ($i < $length) {
            $char = $value[$i];

            if ($char === '\\' && $i + 1 < $length) {
                $next = $value[$i + 1];
                // Escape if next char is ASCII punctuation
                if (strpos($punctuation, $next) !== false) {
                    $result .= $next;
                    $i += 2;

                    continue;
                }
            }

            $result .= $char;
            $i++;
        }

        return $result;
    }

    /**
     * Remove comments from attribute string
     *
     * Supports two comment styles:
     * - Inline: % comment % (removed entirely)
     * - Trailing: % to end of string (removed)
     *
     * Comments are only recognized outside of quoted strings.
     * For example, title="100% done" keeps the % as part of the value.
     */
    public static function removeComments(string $attrStr): string
    {
        $result = '';
        $length = strlen($attrStr);
        $i = 0;

        while ($i < $length) {
            $char = $attrStr[$i];

            // Handle quoted strings - copy them verbatim (including any % inside).
            // A quote inside a name (`#O'Brien`) opens none.
            if (($char === '"' || $char === "'") && str_contains(" \t\r\n\v\f=", substr($result, -1))) {
                $quote = $char;
                $result .= $char;
                $i++;

                // Copy until closing quote, handling escapes
                while ($i < $length) {
                    $c = $attrStr[$i];
                    if ($c === '\\' && $i + 1 < $length) {
                        // Escape sequence - copy both characters
                        $result .= $c . $attrStr[$i + 1];
                        $i += 2;
                    } elseif ($c === $quote) {
                        // Closing quote
                        $result .= $c;
                        $i++;

                        break;
                    } else {
                        $result .= $c;
                        $i++;
                    }
                }

                continue;
            }

            // Quotes and braces inside a comment have no special meaning.
            if ($char === '%') {
                $closePos = strpos($attrStr, '%', $i + 1);
                if ($closePos === false) {
                    break;
                }
                $i = $closePos + 1;

                continue;
            }

            $result .= $char;
            $i++;
        }

        return $result;
    }

    /**
     * Whether a line opens an attribute block that runs past its end, as djot.js reads it:
     * `{` then a valid start of attributes, still open (or inside a quoted value or comment)
     * at the line end. Such a line starts a block, so it never continues a paragraph lazily.
     */
    public static function opensUnclosedBlock(string $line): bool
    {
        // A `{%` line is a block comment here, which ends on its own terms (see tryParseComment()).
        if (($line[0] ?? '') !== '{' || ($line[1] ?? '') === '%') {
            return false;
        }
        $state = 'scan';

        return self::scanLine($line, 1, $state) === null;
    }

    /**
     * Where the attribute block that `{` at $open on $lines[$start] opens ends, as djot.js reads it:
     * [line index, offset of the closing `}`], or null when it fails ($state 'fail'), meets an
     * indented line not past the `{` ($state 'outdented'), or a blank or unindented line comes first.
     * Inside a `%` comment any `}` ends it.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $open
     * @param string|null $state
     *
     * @return array{int, int}|null
     */
    public static function blockEnd(array $lines, int $start, int $open, ?string &$state = null): ?array
    {
        $state = 'scan';
        for ($i = $start, $count = count($lines); $i < $count; $i++) {
            $line = $lines[$i];
            if ($i > $start && trim($line) === '') {
                return null;
            }
            // An indented line not past the brace rejects the block; an unindented one leaves it open.
            $indent = strspn($line, " \t");
            if ($i > $start && $indent <= $open) {
                $state = $indent > 0 ? 'outdented' : $state;

                return null;
            }
            $end = self::scanLine($line, $i === $start ? $open + 1 : 0, $state);
            if ($end !== null) {
                return $state === 'done' ? [$i, $end] : null;
            }
        }

        return null;
    }

    /**
     * Feed one line to djot.js's attribute state machine, the line end included.
     *
     * @param string $line
     * @param int $from
     * @param string $state 'scan' at first, updated in place; 'done' or 'fail' once it stops.
     * @param bool $extended Whether djot-php's extensions apply: a key without `=`, a single-quoted value.
     *
     * @return int|null Where it stopped, or null if the attributes run on past the line.
     */
    public static function scanLine(string $line, int $from, string &$state, bool $extended = false): ?int
    {
        $length = strlen($line);
        for ($i = $from; $i <= $length; $i++) {
            // The line end reads as a newline.
            $char = $line[$i] ?? "\n";
            $keyChar = str_contains(self::KEY_CHARS, $char);
            switch ($state) {
                case 'scan':
                    $state = match (true) {
                        $char === ' ' || $char === "\t" || $char === "\r" || $char === "\n" => 'scan',
                        $char === '}' => 'done',
                        $char === '%' => 'comment',
                        $char === '#' => 'id',
                        $char === '.' => 'class',
                        $keyChar => 'key',
                        default => 'fail',
                    };

                    break;
                case 'comment':
                    $state = $char === '%' ? 'scan' : ($char === '}' ? 'done' : 'comment');

                    break;
                case 'id':
                case 'class':
                case 'bare':
                    $space = self::whitespaceLength($line, $i);
                    if ($space > 0) {
                        $state = 'scan';
                        $i += $space - 1;
                    } elseif ($char === '}') {
                        $state = 'done';
                    } elseif ($state === 'id') {
                        $state = str_contains('][~!@#$%^&*(){}`,.<>\\|=+/?', $char) ? 'fail' : 'id';
                    } elseif (!$keyChar) {
                        $state = 'fail';
                    }

                    break;
                case 'key':
                    $state = match (true) {
                        $char === '=' => 'value',
                        $keyChar => 'key',
                        !$extended => 'fail',
                        $char === '}' => 'done',
                        $char === '%' => 'comment',
                        self::whitespaceLength($line, $i) > 0 => 'scan',
                        default => 'fail',
                    };

                    break;
                case 'value':
                    $state = match (true) {
                        $char === '"' => 'quoted',
                        $extended && $char === "'" => 'squoted',
                        $keyChar => 'bare',
                        default => 'fail',
                    };

                    break;
                case 'quoted':
                case 'squoted':
                    if ($char === '\\') {
                        $i++;
                    } elseif ($char === ($state === 'quoted' ? '"' : "'")) {
                        $state = 'scan';
                    }

                    break;
            }
            if ($state === 'fail' || $state === 'done') {
                return $i;
            }
        }

        return null;
    }

    /**
     * Byte length of the JavaScript `\s` character at $pos, or 0 if there is none.
     */
    private static function whitespaceLength(string $text, int $pos): int
    {
        $byte = $text[$pos] ?? "\n";
        if (str_contains(" \t\n\v\f\r", $byte)) {
            return 1;
        }
        if (ord($byte) < 0xC2) {
            return 0;
        }
        $two = substr($text, $pos, 2);
        if ($two === "\u{00A0}") {
            return 2;
        }
        $three = substr($text, $pos, 3);
        if (
            in_array($three, ["\u{1680}", "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}", "\u{FEFF}"], true)
            || ($three >= "\u{2000}" && $three <= "\u{200A}")
        ) {
            return 3;
        }

        return 0;
    }
}
