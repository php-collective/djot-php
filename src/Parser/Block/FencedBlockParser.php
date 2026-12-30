<?php

declare(strict_types=1);

namespace Djot\Parser\Block;

use Djot\Parser\Utility\AttributeParser;

/**
 * Parser utilities for fenced blocks (code blocks, divs, raw blocks).
 *
 * This class handles detection and content extraction for:
 * - Code blocks (``` or ~~~)
 * - Divs (:::)
 * - Raw blocks (``` =format)
 * - Comments ({% ... %})
 */
class FencedBlockParser
{
    /**
     * What `\s` matches in a regex.
     *
     * @var string
     */
    protected const WHITESPACE = " \t\n\r\v\f";

    /**
     * The info strings with spaces that open a code block: a language with line numbers (`#`, `#=5`),
     * a `[label]`, or both. djot.js allows no spaces.
     *
     * @var string
     */
    public const SPACED_INFO = '/^(?:(?:[^\s\[]+\s*)?\[[^\]]+\]|[^\s\[]+\s+#(?:=\d+)?(?:\s*\[[^\]]+\])?)$/';

    /**
     * Check if a line opens a code block fence.
     *
     * @param string $line The line to check
     *
     * @return array{fence: string, char: string, length: int, info: string, indent: string}|null
     */
    public function parseCodeFenceOpener(string $line): ?array
    {
        // Fast early exit: code blocks start with ` or ~ (possibly after whitespace)
        $trimmed = ltrim($line);
        if ($trimmed === '' || ($trimmed[0] !== '`' && $trimmed[0] !== '~')) {
            return null;
        }

        // Match opening fence: 3+ backticks or tildes, optionally with leading whitespace
        if (!preg_match('/^(\s*)(`{3,}|~{3,})(.*)$/', $line, $matches)) {
            return null;
        }

        $indent = $matches[1];
        $fence = $matches[2];
        $fenceChar = $fence[0];
        $fenceLength = strlen($fence);
        $info = trim($matches[3]);
        if (str_contains($info, '`')) {
            return null;
        }
        if (
            preg_match('/\s/', $info) === 1
            && preg_match(self::SPACED_INFO, $info) !== 1
        ) {
            return null;
        }

        return [
            'fence' => $fence,
            'char' => $fenceChar,
            'length' => $fenceLength,
            'info' => $info,
            'indent' => $indent,
        ];
    }

    /**
     * Check if a line closes a code block fence.
     *
     * @param string $line The line to check
     * @param string $fenceChar The fence character (` or ~)
     * @param int $fenceLength The minimum fence length required
     *
     * @return bool True if this line closes the fence
     */
    public function isCodeFenceCloser(string $line, string $fenceChar, int $fenceLength): bool
    {
        return $this->isRunOfAtLeast($line, $fenceChar, $fenceLength, strspn($line, self::WHITESPACE));
    }

    /**
     * Whether $line holds nothing but a run of at least $length $char from $at on.
     *
     * Not a regex: PCRE refuses a `{n,}` quantifier above 65535.
     */
    protected function isRunOfAtLeast(string $line, string $char, int $length, int $at): bool
    {
        $run = strspn($line, $char, $at);

        return $run >= $length && $at + $run + strspn($line, self::WHITESPACE, $at + $run) === strlen($line);
    }

    /**
     * Check if a line opens a div fence.
     *
     * Supports two opener styles:
     * - Bareword class: `::: foo` (spec)
     * - Attribute block: `::: {#id .foo}` (extension, lenient parse)
     *
     * @param string $line The line to check
     *
     * @return array{fence: string, length: int, className: string, attributes: array<string, string>}|null
     */
    public function parseDivFenceOpener(string $line): ?array
    {
        $line = ltrim($line, " \t");
        // Fast early exit: divs start with :
        if (!isset($line[0]) || $line[0] !== ':') {
            return null;
        }

        // Match opening fence: 3+ colons with optional class or attribute block
        if (!preg_match('/^(:{3,})\s*(.*)$/', $line, $matches)) {
            return null;
        }

        $tail = trim($matches[2]);
        $className = '';
        $attributes = [];

        if ($tail !== '') {
            if (str_starts_with($tail, '{') && str_ends_with($tail, '}')) {
                $attributes = AttributeParser::parse(substr($tail, 1, -1));
                if (isset($attributes['class'])) {
                    $className = $attributes['class'];
                    unset($attributes['class']);
                }
            } elseif (preg_match('/^[A-Za-z0-9_-]+$/', $tail) === 1) {
                $className = $tail;
            } else {
                return null;
            }
        }

        return [
            'fence' => $matches[1],
            'length' => strlen($matches[1]),
            'className' => $className,
            'attributes' => $attributes,
        ];
    }

    /**
     * Check if a line closes a div fence.
     *
     * @param string $line The line to check
     * @param int $fenceLength The minimum fence length required
     *
     * @return bool True if this line closes the fence
     */
    public function isDivFenceCloser(string $line, int $fenceLength): bool
    {
        return $this->isRunOfAtLeast($line, ':', $fenceLength, 0);
    }

    /**
     * Check if a line opens a raw block.
     *
     * @param string $line The line to check
     *
     * @return array{fence: string, length: int, format: string, indent: string}|null
     */
    public function parseRawBlockOpener(string $line): ?array
    {
        // Fast early exit: raw blocks start with ` and contain =
        if (($line[strspn($line, " \t")] ?? '') !== '`' || !str_contains($line, '=')) {
            return null;
        }

        // Match opening fence with =format, with or without whitespace before =.
        if (!preg_match('/^([ \t]*)(`{3,})[ \t]*=(\w+)[ \t]*$/', $line, $matches)) {
            return null;
        }

        return [
            'fence' => $matches[2],
            'length' => strlen($matches[2]),
            'format' => $matches[3],
            'indent' => $matches[1],
        ];
    }

    /**
     * Check if a line opens a comment block.
     *
     * Block-level comments are only recognized when:
     * - The comment spans multiple lines (no closing %} on same line), OR
     * - The comment is alone on the line (nothing meaningful after %})
     *
     * Single-line comments with content after them like `{% comment %} text`
     * should be handled as inline comments by the inline parser.
     *
     * @param string $line The line to check
     *
     * @return bool True if this line opens a block comment
     */
    public function isCommentOpener(string $line): bool
    {
        $trimmed = trim($line);
        if (!str_starts_with($trimmed, '{%')) {
            return false;
        }

        $closePos = AttributeParser::findEnd($trimmed);
        if ($closePos === null) {
            return true;
        }

        return trim(substr($trimmed, $closePos + 1)) === '';
    }

    /**
     * Check if a line opens a fenced comment block (%%%).
     *
     * This is an extension to support multi-line comments with blank lines,
     * which the standard {% %} syntax cannot handle.
     *
     * @param string $line The line to check
     *
     * @return array{fence: string, length: int}|null
     */
    public function parseFencedCommentOpener(string $line): ?array
    {
        $trimmed = trim($line);

        // Fast early exit: fenced comments start with %
        if (!isset($trimmed[0]) || $trimmed[0] !== '%') {
            return null;
        }

        // Match opening fence: 3+ percent signs
        if (!preg_match('/^(%{3,})\s*$/', $trimmed, $matches)) {
            return null;
        }

        return [
            'fence' => $matches[1],
            'length' => strlen($matches[1]),
        ];
    }

    /**
     * Check if a line closes a fenced comment block.
     *
     * @param string $line The line to check
     * @param int $fenceLength The minimum fence length required
     *
     * @return bool True if this line closes the fence
     */
    public function isFencedCommentCloser(string $line, int $fenceLength): bool
    {
        return $this->isRunOfAtLeast($line, '%', $fenceLength, strspn($line, self::WHITESPACE));
    }

    /**
     * Remove indent from a content line.
     *
     * @param string $line The line to process
     * @param int $indentLen Maximum indent to remove
     *
     * @return string The line with indent removed
     */
    public function removeIndent(string $line, int $indentLen): string
    {
        if ($indentLen > 0 && preg_match('/^(\s{0,' . $indentLen . '})(.*)$/', $line, $lineMatch)) {
            return $lineMatch[2];
        }

        return $line;
    }
}
