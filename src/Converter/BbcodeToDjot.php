<?php

declare(strict_types=1);

namespace Djot\Converter;

/**
 * Converts BBCode markup to Djot
 *
 * Useful for migrating forum content to Djot format.
 */
class BbcodeToDjot
{
    /**
     * Quotes and lists nested deeper lose their tags; each level is a prefix on every line.
     *
     * @var int
     */
    protected const MAX_DEPTH = 100;

    /**
     * Code and link destinations, by the placeholder that keeps them from every other conversion
     *
     * @var array<string, string>
     */
    protected array $literals = [];

    /**
     * Convert BBCode to Djot markup
     */
    public function convert(string $bbcode): string
    {
        $djot = $bbcode;

        // Normalize line endings
        $djot = str_replace("\r\n", "\n", $djot);
        $djot = str_replace("\r", "\n", $djot);

        $this->literals = [];
        $djot = $this->convertCode($djot);
        $djot = $this->convertImages($djot);
        $djot = $this->convertLinks($djot);
        $djot = $this->escapeText($djot);
        $djot = $this->convertBasicFormatting($djot);
        $djot = $this->convertContainers($djot);

        // Other elements
        $djot = $this->convertOther($djot);

        // Clean up
        $djot = $this->cleanup($djot);
        $djot = preg_replace_callback(
            '/\{([-_])[^{}]*\1\}/',
            static fn (array $match): string => BracedMarkup::escape($match[0]),
            $djot,
        ) ?? $djot;

        return $this->restoreLiterals($djot);
    }

    protected function holdLiteral(string $djot): string
    {
        $placeholder = "\x02L" . count($this->literals) . "\x02";
        $this->literals[$placeholder] = str_contains($djot, "\x02") ? strtr($djot, $this->literals) : $djot;

        return $placeholder;
    }

    /**
     * Put the literals back; a code block inside a quote or list item gets its prefix on every line.
     */
    protected function restoreLiterals(string $djot): string
    {
        $djot = preg_replace_callback(
            '/^((?:[ >]|[-+*] |[0-9a-zA-Z]+\. )*)(\x02L\d+\x02)$/m',
            function (array $match): string {
                $prefix = (string)preg_replace('/[^>]/', ' ', $match[1]);

                return $match[1] . str_replace("\n", "\n" . $prefix, $this->literals[$match[2]] ?? $match[2]);
            },
            $djot,
        ) ?? $djot;

        return strtr($djot, $this->literals);
    }

    /**
     * BBCode has no `_`, `*` or backtick markup, so they are text, apart from the `[*]` of a list.
     */
    protected function escapeText(string $text): string
    {
        return preg_replace('/(?<!\[)(?<!\[\/)(?:(?<=\S)\*|\*(?=\S))|[_`]/', '\\\\$0', $text) ?? $text;
    }

    /**
     * $text between $mark, which needs braces next to a space.
     */
    protected function wrapInline(string $text, string $mark): string
    {
        if (trim($text) === '') {
            return $text;
        }

        return preg_match('/^\s|\s$/', $text) === 1 ? '{' . $mark . $text . $mark . '}' : $mark . $text . $mark;
    }

    protected function convertBasicFormatting(string $text): string
    {
        // Bold [b]...[/b] -> *...*
        $text = preg_replace_callback('/\[b\](.*?)\[\/b\]/is', fn (array $match): string => $this->wrapInline($match[1], '*'), $text) ?? $text;

        // Italic [i]...[/i] -> _..._
        $text = preg_replace_callback('/\[i\](.*?)\[\/i\]/is', fn (array $match): string => $this->wrapInline($match[1], '_'), $text) ?? $text;

        // Underline [u]...[/u] -> {+...+} (using insert as closest equivalent)
        $text = preg_replace('/\[u\](.*?)\[\/u\]/is', '{+$1+}', $text) ?? $text;

        // Strikethrough [s]...[/s] -> {-...-}
        $text = preg_replace('/\[s\](.*?)\[\/s\]/is', '{-$1-}', $text) ?? $text;

        // Size [size=X]...[/size] - no direct equivalent, strip tags
        $text = preg_replace('/\[size=[^\]]*\](.*?)\[\/size\]/is', '$1', $text) ?? $text;

        // Color [color=X]...[/color] - no direct equivalent, strip tags
        $text = preg_replace('/\[color=[^\]]*\](.*?)\[\/color\]/is', '$1', $text) ?? $text;

        // Font [font=X]...[/font] - no direct equivalent, strip tags
        $text = preg_replace('/\[font=[^\]]*\](.*?)\[\/font\]/is', '$1', $text) ?? $text;

        return $text;
    }

    protected function convertLinks(string $text): string
    {
        // [url=http://...]text[/url] -> [text](url)
        $text = preg_replace_callback(
            '/\[url=([^\]]+)\](.*?)\[\/url\]/is',
            fn (array $match): string => $this->link($match[2], $match[1]),
            $text,
        ) ?? $text;

        // [url]http://...[/url] -> <url> (autolink)
        $text = preg_replace_callback(
            '/\[url\](.*?)\[\/url\]/is',
            fn (array $match): string => $this->holdLiteral('<' . $match[1] . '>'),
            $text,
        ) ?? $text;

        // [email=address]text[/email] -> [text](mailto:...)
        $text = preg_replace_callback(
            '/\[email=([^\]]+)\](.*?)\[\/email\]/is',
            fn (array $match): string => $this->link($match[2], 'mailto:' . trim($match[1], " \"'")),
            $text,
        ) ?? $text;

        // [email]...[/email] -> <mailto:...>
        $text = preg_replace_callback(
            '/\[email\](.*?)\[\/email\]/is',
            fn (array $match): string => $this->holdLiteral('<mailto:' . $match[1] . '>'),
            $text,
        ) ?? $text;

        // Only the ID, the tag itself is converted later
        $text = preg_replace_callback(
            '/(?<=\[youtube\])[a-zA-Z0-9_-]+(?=\[\/youtube\])/i',
            fn (array $match): string => $this->holdLiteral($match[0]),
            $text,
        ) ?? $text;

        $text = $this->holdBareUrls($text, true);

        return $text;
    }

    /**
     * Hold the brackets as well: `[b]` with the text `b` would be a tag.
     */
    protected function link(string $text, string $url): string
    {
        return $this->holdLiteral('[') . $this->holdBareUrls($text, false) . $this->holdLiteral('](' . $url . ')');
    }

    /**
     * Keep the `_` of URLs in the text; a link cannot hold another link.
     */
    protected function holdBareUrls(string $text, bool $asLink): string
    {
        return preg_replace_callback(
            '/\bhttps?:\/\/[^\s\[\]<>()\x02]*_[^\s\[\]<>()\x02]*(?<![.,;:!?\'"])/i',
            fn (array $match): string => $this->holdLiteral($asLink ? '<' . $match[0] . '>' : str_replace('_', '\\_', $match[0])),
            $text,
        ) ?? $text;
    }

    protected function convertImages(string $text): string
    {
        // [img]url[/img] -> ![](url)
        $text = preg_replace_callback(
            '/\[img\](.*?)\[\/img\]/is',
            fn (array $match): string => '![](' . $this->holdLiteral($match[1]) . ')',
            $text,
        ) ?? $text;

        // [img=WxH]url[/img] -> ![](url)
        $text = preg_replace_callback(
            '/\[img=[^\]]*\](.*?)\[\/img\]/is',
            fn (array $match): string => '![](' . $this->holdLiteral($match[1]) . ')',
            $text,
        ) ?? $text;

        return $text;
    }

    protected function convertCode(string $text): string
    {
        // [code=lang]...[/code] and [code]...[/code] -> ```lang\n...\n```
        // [c]...[/c] and [icode]...[/icode] -> `...`
        // Search a lowercase copy, once per tag without an end, so that open tags cost no rescan.
        $lower = strtolower($text);
        $unclosed = [];
        $result = '';
        $offset = 0;
        preg_match_all('/\[(code|c|icode)(?:(?<=code)=([^\]]+))?\]/', $lower, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            [$open, $at] = $tag[0];
            $name = $tag[1][0];
            if ($at < $offset || isset($unclosed[$name])) {
                continue;
            }
            $start = $at + strlen($open);
            $end = strpos($lower, '[/' . $name . ']', $start);
            if ($end === false) {
                $unclosed[$name] = true;

                continue;
            }
            $code = substr($text, $start, $end - $start);
            $result .= substr($text, $offset, $at - $offset)
                . ($name === 'code' ? $this->codeBlock($code, $tag[2][0] ?? '') : $this->holdLiteral($this->codeSpan($code)));
            $offset = $end + strlen($name) + 3;
        }

        return $result . substr($text, $offset);
    }

    protected function codeBlock(string $code, string $language): string
    {
        $code = trim((string)preg_replace('/^(?:[ \t]*\n)+/', '', $code, 1), "\n");
        // A leading `=` would make the fence a raw HTML block.
        $language = ltrim(ltrim(trim($language), '='));
        $fence = str_repeat('`', max(3, $this->longestBacktickRun($code) + 1));

        return "\n\n" . $this->holdLiteral($fence . $language . "\n" . rtrim($code) . "\n" . $fence) . "\n\n";
    }

    protected function codeSpan(string $code): string
    {
        if (trim($code) === '') {
            return $code;
        }
        $mark = str_repeat('`', $this->longestBacktickRun($code) + 1);
        $before = str_starts_with($code, '`') ? ' ' : '';
        $after = str_ends_with($code, '`') ? ' ' : '';

        return $mark . $before . $code . $after . $mark;
    }

    protected function longestBacktickRun(string $code): int
    {
        preg_match_all('/`+/', $code, $runs);

        return $runs[0] === [] ? 0 : max(array_map('strlen', $runs[0]));
    }

    /**
     * Convert [quote] and [list] in one pass, so that each can hold the other.
     */
    protected function convertContainers(string $text): string
    {
        // The open tags, outermost first: what each is, its argument, its text so far and the text before each `[*]`.
        /** @var list<string> $types */
        $types = [''];
        $arguments = [''];
        $contents = [''];
        $items = [[]];
        $top = 0;
        $close = function () use (&$types, &$arguments, &$contents, &$items, &$top): string {
            $type = (string)array_pop($types);
            $argument = (string)array_pop($arguments);
            $content = (string)array_pop($contents);
            $before = array_pop($items) ?? [];
            $top--;
            $contents[$top] .= $type === 'quote'
                ? $this->formatAsBlockquote($content, $argument)
                : $this->formatAsList($before, $content, $argument);

            return $type;
        };

        $open = $ignored = ['quote' => 0, 'list' => 0];
        $end = 0;
        preg_match_all('/\[(\/?)(?:(quote|list)(?:[= ]([^\]]*))?|\*)\]/i', $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            [$source, $at] = $tag[0];
            $contents[$top] .= substr($text, $end, $at - $end);
            $end = $at + strlen($source);
            $isClosing = ($source[1] ?? '') === '/';
            $type = isset($tag[2]) ? strtolower($tag[2][0]) : '';
            if ($type === '') {
                if ($types[$top] !== 'list') {
                    $contents[$top] .= $source;
                } elseif (!$isClosing) {
                    $items[$top][] = $contents[$top];
                    $contents[$top] = '';
                }
            } elseif (!$isClosing && $top >= self::MAX_DEPTH) {
                $ignored[$type]++;
            } elseif (!$isClosing) {
                $types[] = $type;
                $arguments[] = $tag[3][0] ?? '';
                $contents[] = '';
                $items[] = [];
                $top++;
                $open[$type]++;
            } elseif ($ignored[$type] > 0) {
                $ignored[$type]--;
            } elseif ($open[$type] > 0) {
                // A closing tag also ends what was left open inside.
                do {
                    $closed = $close();
                    $open[$closed]--;
                } while ($closed !== $type);
            }
        }
        $contents[$top] .= substr($text, $end);
        while ($top > 0) {
            $close();
        }

        return $contents[0];
    }

    /**
     * @param array<string> $items The text before the first item, then all items but the last
     * @param string $last
     * @param string $type `1`, `a`, `A`, `i`, `I`, or empty for bullets
     */
    protected function formatAsList(array $items, string $last, string $type): string
    {
        if ($items === []) {
            return "\n\n" . trim($last) . "\n\n";
        }
        $items[] = $last;
        $before = trim((string)array_shift($items));
        $type = trim($type, " \"'");
        if (in_array($type, ['a', 'A'], true) && count($items) > 26) {
            $type = '1';
        }

        $output = $before === '' ? "\n\n" : "\n\n" . $before . "\n\n";
        foreach ($items as $index => $item) {
            $marker = match ($type) {
                '1' => ($index + 1) . '. ',
                'a', 'A' => substr($type === 'a' ? 'abcdefghijklmnopqrstuvwxyz' : 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', $index, 1) . '. ',
                'i' => strtolower($this->roman($index + 1)) . '. ',
                'I' => $this->roman($index + 1) . '. ',
                default => '- ',
            };
            $output .= $marker . preg_replace('/\n(?=[^\n])/', "\n" . str_repeat(' ', strlen($marker)), trim($item)) . "\n";
        }

        return $output . "\n";
    }

    protected function roman(int $number): string
    {
        $result = '';
        $values = ['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1];
        foreach ($values as $numeral => $value) {
            $result .= str_repeat($numeral, intdiv($number, $value));
            $number %= $value;
        }

        return $result;
    }

    /**
     * Format content as a Djot blockquote.
     */
    protected function formatAsBlockquote(string $content, ?string $author): string
    {
        $content = trim($content);
        $lines = explode("\n", $content);
        $quoted = array_map(fn ($line) => '> ' . $line, $lines);

        // Ensure blank line before blockquote for proper Djot block separation
        $output = "\n\n" . implode("\n", $quoted) . "\n";

        if ($author !== null && $author !== '') {
            $output .= '^ ' . $this->formatAttribution($author) . "\n";
        }

        return $output . "\n";
    }

    /**
     * Parse BBCode quote attribution and format as "name (datetime) #id".
     *
     * Handles formats like:
     * - username
     * - username date="2024-01-01"
     * - "9" name="user" date="2024-01-01 12:30"
     * - id="9" name="user" date="2024-01-01"
     */
    protected function formatAttribution(string $attribution): string
    {
        $attribution = trim($attribution);
        $remaining = $attribution;

        $id = null;
        $name = null;
        $datetime = null;

        // Extract id="..." or bare "..." at start (post/message ID)
        if (preg_match('/^["\'](\d+)["\']/', $remaining, $m)) {
            $id = $m[1];
            $remaining = trim(substr($remaining, strlen($m[0])));
        } elseif (preg_match('/\bid=["\']?(\d+)["\']?/i', $remaining, $m)) {
            $id = $m[1];
            $remaining = str_replace($m[0], '', $remaining);
        }

        // Extract name="..."
        if (preg_match('/\bname=["\']([^"\']+)["\']/i', $remaining, $m)) {
            $name = $m[1];
            $remaining = str_replace($m[0], '', $remaining);
        }

        // Extract date="..." (may include time)
        if (preg_match('/\bdate=["\']([^"\']+)["\']/i', $remaining, $m)) {
            $datetime = $m[1];
            $remaining = str_replace($m[0], '', $remaining);
        }

        // Extract time="..." separately if present
        if (preg_match('/\btime=["\']([^"\']+)["\']/i', $remaining, $m)) {
            $datetime = $datetime !== null ? $datetime . ' ' . $m[1] : $m[1];
            $remaining = str_replace($m[0], '', $remaining);
        }

        // If no name attribute found, use remaining text as name
        $remaining = trim($remaining);
        if ($name === null && $remaining !== '') {
            $name = $remaining;
        }

        // Build output: name (datetime) #id
        $output = $name ?? '';

        if ($datetime !== null) {
            $output .= ' (' . $datetime . ')';
        }

        if ($id !== null) {
            $output .= ' #' . $id;
        }

        return trim($output);
    }

    protected function convertOther(string $text): string
    {
        // [hr] -> ---
        $text = preg_replace('/\[hr\]/i', "\n---\n", $text) ?? $text;

        // [center]...[/center] - no equivalent, strip tags
        $text = preg_replace('/\[center\](.*?)\[\/center\]/is', '$1', $text) ?? $text;

        // [left]...[/left] - no equivalent, strip tags
        $text = preg_replace('/\[left\](.*?)\[\/left\]/is', '$1', $text) ?? $text;

        // [right]...[/right] - no equivalent, strip tags
        $text = preg_replace('/\[right\](.*?)\[\/right\]/is', '$1', $text) ?? $text;

        // [spoiler]...[/spoiler] -> ::: spoiler\n...\n:::
        $text = preg_replace_callback(
            '/\[spoiler(?:=([^\]]+))?\](.*?)\[\/spoiler\]/is',
            function ($m) {
                $titleAttr = !empty($m[1]) ? '{title="' . trim($m[1]) . "\"}\n" : '';
                $content = trim($m[2]);

                return "{$titleAttr}::: spoiler\n{$content}\n:::\n";
            },
            $text,
        ) ?? $text;

        // [table]...[/table] - basic table conversion
        $text = $this->convertTables($text);

        // [youtube]ID[/youtube] -> ![](https://youtube.com/watch?v=ID)
        $text = preg_replace(
            '/\[youtube\](\x02L\d+\x02)\[\/youtube\]/i',
            '![YouTube Video](https://www.youtube.com/watch?v=$1)',
            $text,
        ) ?? $text;

        // [sup]...[/sup] -> ^...^
        $text = preg_replace_callback('/\[sup\](.*?)\[\/sup\]/is', fn (array $match): string => $this->wrapInline($match[1], '^'), $text) ?? $text;

        // [sub]...[/sub] -> ~...~
        $text = preg_replace_callback('/\[sub\](.*?)\[\/sub\]/is', fn (array $match): string => $this->wrapInline($match[1], '~'), $text) ?? $text;

        return $text;
    }

    protected function convertTables(string $text): string
    {
        return preg_replace_callback(
            '/\[table\](.*?)\[\/table\]/is',
            function ($m) {
                $content = $m[1];
                $rows = [];
                $isFirst = true;

                // Extract rows
                preg_match_all('/\[tr\](.*?)\[\/tr\]/is', $content, $rowMatches);

                foreach ($rowMatches[1] as $row) {
                    $cells = [];

                    // Extract cells (th or td)
                    preg_match_all('/\[t[hd]\](.*?)\[\/t[hd]\]/is', $row, $cellMatches);

                    foreach ($cellMatches[1] as $cell) {
                        $cells[] = str_replace('|', '\\|', trim($cell));
                    }

                    if ($cells) {
                        $rows[] = '| ' . implode(' | ', $cells) . ' |';

                        // Add separator after first row (header)
                        if ($isFirst) {
                            $separator = array_fill(0, count($cells), '---');
                            $rows[] = '| ' . implode(' | ', $separator) . ' |';
                            $isFirst = false;
                        }
                    }
                }

                // Ensure blank line before table for proper Djot block separation
                return "\n\n" . implode("\n", $rows) . "\n\n";
            },
            $text,
        ) ?? $text;
    }

    protected function cleanup(string $text): string
    {
        // Remove any remaining BBCode closing tags [/tag]
        $text = preg_replace('/\[\/[a-z][a-z0-9]*\]/i', '', $text) ?? $text;

        // Remove remaining BBCode opening tags with = attribute [tag=value]
        $text = preg_replace('/\[[a-z][a-z0-9]*=[^\]]*\]/i', '', $text) ?? $text;

        // Normalize multiple blank lines
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        // Trim
        return trim($text) . "\n";
    }
}
