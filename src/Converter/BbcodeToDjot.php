<?php

declare(strict_types=1);

namespace Djot\Converter;

use Closure;
use Djot\Util\StringUtil;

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
     * Start of the placeholders, which is not in the source
     */
    protected string $literalKey = '';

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
        do {
            $this->literalKey = "\x02L" . bin2hex(random_bytes(6)) . 'x';
        } while (str_contains($djot, $this->literalKey));
        $djot = $this->convertCode($djot);
        $djot = $this->convertImages($djot);
        $djot = $this->convertLinks($djot);
        $djot = $this->escapeText($djot);
        $djot = $this->convertBasicFormatting($djot);
        // First, so that the prefixes of quotes and list items reach all of their lines
        $djot = $this->convertBlocks($djot);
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
        $placeholder = $this->literalKey . count($this->literals) . "\x02";
        // Not strtr(), which reads all literals each time.
        $this->literals[$placeholder] = (string)preg_replace_callback(
            '/\x02L\w+\x02/',
            fn (array $match): string => $this->literals[$match[0]] ?? $match[0],
            $djot,
        );

        return $placeholder;
    }

    /**
     * Put the literals back; a code block inside a quote or list item gets its prefix on every line.
     */
    protected function restoreLiterals(string $djot): string
    {
        $djot = preg_replace_callback(
            '/^((?:[ >]|[-+*] |[0-9a-zA-Z]+\. )*)(\x02L\w+\x02)$/m',
            function (array $match): string {
                $prefix = (string)preg_replace('/[^>]/', ' ', $match[1]);

                return $match[1] . str_replace("\n", "\n" . $prefix, $this->literals[$match[2]] ?? $match[2]);
            },
            $djot,
        ) ?? $djot;

        return strtr($djot, $this->literals);
    }

    /**
     * BBCode has no `_`, `*`, backtick or brace markup, so they are text, apart from the `[*]` of a list.
     */
    protected function escapeText(string $text): string
    {
        return preg_replace('/(?<!\[)(?<!\[\/)(?:(?<=\S)\*|\*(?=\S))|[_`{}]/', '\\\\$0', $text) ?? $text;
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
        $text = $this->replaceTags($text, 'b', fn (string $content): string => $this->wrapInline($content, '*'));
        $text = $this->replaceTags($text, 'i', fn (string $content): string => $this->wrapInline($content, '_'));
        // An insertion is the closest to an underline.
        $text = $this->replaceTags($text, 'u', static fn (string $content): string => '{+' . $content . '+}');
        $text = $this->replaceTags($text, 's', static fn (string $content): string => '{-' . $content . '-}');

        // No equivalent in Djot
        return $this->stripTags($text, ['size', 'color', 'font']);
    }

    /**
     * @param string $text
     * @param array<string> $names
     */
    protected function stripTags(string $text, array $names): string
    {
        foreach ($names as $name) {
            $text = $this->replaceTags($text, $name, static fn (string $content): string => $content);
        }

        return $text;
    }

    protected function convertLinks(string $text): string
    {
        // [url=http://...]text[/url] -> [text](url), [url]http://...[/url] -> <url>
        $text = $this->replaceTags(
            $text,
            'url',
            fn (string $content, string $url): string => $url === '' ? $this->holdLiteral('<' . $content . '>') : $this->link($content, $url),
        );

        // [email=address]text[/email] -> [text](mailto:...), [email]...[/email] -> <mailto:...>
        $text = $this->replaceTags(
            $text,
            'email',
            fn (string $content, string $address): string => $address === ''
                ? $this->holdLiteral('<mailto:' . $content . '>')
                : $this->link($content, 'mailto:' . trim($address, " \"'")),
        );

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
        return $this->holdLiteral('[') . $this->holdBareUrls($text, false) . $this->holdLiteral(']' . LinkDestination::format($url));
    }

    /**
     * Keep the `_` of URLs in the text; a link cannot hold another link.
     */
    protected function holdBareUrls(string $text, bool $asLink): string
    {
        $part = '[^\s\[\]<>()\x02]++';

        return preg_replace_callback(
            '/\bhttps?:\/\/(?:' . $part . '|\((?:' . $part . '|\((?:' . $part . ')?\))*+\))++/i',
            function (array $match) use ($asLink): string {
                $url = rtrim($match[0], '.,;:!?\'"');
                if (!str_contains($url, '_')) {
                    return $match[0];
                }

                return $this->holdLiteral($asLink ? '<' . $url . '>' : str_replace('_', '\\_', $url)) . substr($match[0], strlen($url));
            },
            $text,
        ) ?? $text;
    }

    protected function convertImages(string $text): string
    {
        // [img]url[/img] and [img=WxH]url[/img] -> ![](url)
        return $this->replaceTags($text, 'img', fn (string $url): string => '![]' . $this->holdLiteral(LinkDestination::format($url)));
    }

    protected function convertCode(string $text): string
    {
        // [code=lang]...[/code] and [code]...[/code] -> ```lang\n...\n```
        // [c]...[/c] and [icode]...[/icode] -> `...`
        return $this->replaceTags(
            $text,
            'code|c|icode',
            fn (string $code, string $language, string $tag): string => $tag === 'code'
                ? $this->codeBlock($code, strtolower($language))
                : $this->holdLiteral($this->codeSpan($code)),
        );
    }

    /**
     * Replace each `[tag]...[/tag]` and `[tag=argument]...[/tag]` with what $replace makes of the content, the
     * argument and the tag. The first end tag counts, and a tag without one stays.
     *
     * Not a regex: `.*?` searches the rest of the text again for every open tag.
     *
     * @param string $text
     * @param string $names Tag names, separated by `|`
     * @param \Closure(string, string, string): string $replace
     */
    protected function replaceTags(string $text, string $names, Closure $replace): string
    {
        if (preg_match_all('/\[(' . $names . ')(?:=([^\]]++))?\]/i', $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return $text;
        }
        $lower = strtolower($text);
        $unclosed = [];
        $result = '';
        $offset = 0;
        foreach ($tags as $tag) {
            [$open, $at] = $tag[0];
            $name = strtolower($tag[1][0]);
            if ($at < $offset || isset($unclosed[$name])) {
                continue;
            }
            $start = $at + strlen($open);
            $end = strpos($lower, '[/' . $name . ']', $start);
            if ($end === false) {
                $unclosed[$name] = true;

                continue;
            }
            $result .= substr($text, $offset, $at - $offset) . $replace(substr($text, $start, $end - $start), $tag[2][0] ?? '', $name);
            $offset = $end + strlen($name) + 3;
        }

        return $result . substr($text, $offset);
    }

    protected function codeBlock(string $code, string $language): string
    {
        $code = trim((string)preg_replace('/^(?:[ \t]*\n)+/', '', $code, 1), "\n");
        // A leading `=` would make the fence a raw HTML block.
        $language = ltrim(ltrim(trim($language), '='));
        $fence = StringUtil::findSafeCodeFence($code, 3);

        return "\n\n" . $this->holdLiteral($fence . $language . "\n" . rtrim($code) . "\n" . $fence) . "\n\n";
    }

    protected function codeSpan(string $code): string
    {
        if (trim($code) === '') {
            return $code;
        }
        $mark = StringUtil::findSafeCodeFence($code);
        $before = str_starts_with($code, '`') ? ' ' : '';
        $after = str_ends_with($code, '`') ? ' ' : '';

        return $mark . $before . $code . $after . $mark;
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
        $isOrdered = in_array($type, ['1', 'a', 'A', 'i', 'I'], true);
        if (!ListNumber::supports($type, 1, count($items))) {
            $type = '1';
        }

        $output = $before === '' ? "\n\n" : "\n\n" . $before . "\n\n";
        foreach ($items as $index => $item) {
            $marker = $isOrdered ? ListNumber::format($type, $index + 1) . '. ' : '- ';
            if (!$isOrdered && str_starts_with(ltrim($item), '---')) {
                // `- ---` is a rule of its own.
                $marker = "-\n  ";
            }
            $output .= $marker . preg_replace('/\n(?=[^\n])/', "\n" . str_repeat(' ', $isOrdered ? strlen($marker) : 2), trim($item)) . "\n";
        }

        return $output . "\n";
    }

    /**
     * Format content as a Djot blockquote.
     */
    protected function formatAsBlockquote(string $content, ?string $author): string
    {
        $content = (string)preg_replace("/\n{3,}/", "\n\n", trim($content));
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

    protected function convertBlocks(string $text): string
    {
        // [hr] -> ---
        $text = preg_replace('/\[hr\]/i', "\n\n---\n\n", $text) ?? $text;

        // No equivalent in Djot
        $text = $this->stripTags($text, ['center', 'left', 'right']);

        // [spoiler]...[/spoiler] -> ::: spoiler\n...\n:::
        $text = $this->replaceTags($text, 'spoiler', static function (string $content, string $title): string {
            $title = trim((string)preg_replace(['/\s+/', '/^ ?(["\'])(.*)\1 ?$/'], [' ', '$2'], $title));
            // escapeText() has been here, so a backslash may be an escape already.
            $title = (string)preg_replace('/"|\\\\(?![*_`{}])/', '\\\\$0', $title);
            $attribute = $title === '' || $title === '0' ? '' : '{title="' . $title . "\"}\n";

            return "\n\n" . $attribute . "::: spoiler\n" . trim($content) . "\n:::\n\n";
        });

        // [table]...[/table] - basic table conversion
        return $this->convertTables($text);
    }

    protected function convertOther(string $text): string
    {
        // [youtube]ID[/youtube] -> ![](https://youtube.com/watch?v=ID)
        $text = preg_replace(
            '/\[youtube\](\x02L\w+\x02)\[\/youtube\]/i',
            '![YouTube Video](https://www.youtube.com/watch?v=$1)',
            $text,
        ) ?? $text;

        $text = $this->replaceTags($text, 'sup', fn (string $content): string => $this->wrapInline($content, '^'));
        $text = $this->replaceTags($text, 'sub', fn (string $content): string => $this->wrapInline($content, '~'));

        return $text;
    }

    protected function convertTables(string $text): string
    {
        return $this->replaceTags($text, 'table', function (string $content): string {
            $rows = [];
            $outside = $this->replaceTags($content, 'tr', function (string $row) use (&$rows): string {
                $cells = [];
                // The end tag of a cell is not always that of its start tag.
                $row = (string)preg_replace('/\[(\/?)th\]/i', '[$1td]', $row);
                $outside = $this->replaceTags($row, 'td', function (string $cell) use (&$cells): string {
                    $cells[] = $this->escapeCell(trim($this->convertContainers($cell)));

                    return "\n\n";
                });
                if ($cells !== []) {
                    $rows[] = '| ' . implode(' | ', $cells) . ' |';
                    // The first row is the header.
                    if (count($rows) === 1) {
                        $rows[] = '|' . str_repeat('---|', count($cells));
                    }
                }

                return "\n\n" . $outside . "\n\n";
            });
            // Text outside the cells goes before the table, as browsers do with HTML.
            $outside = (string)preg_replace('/\[\/?(?:t[rdh]|thead|tbody|tfoot)(?:[= ][^\]]*)?\]/i', "\n\n", $outside);

            // Djot needs a blank line before a table.
            return "\n\n" . trim($outside) . "\n\n" . implode("\n", $rows) . "\n\n";
        });
    }

    /**
     * Alone in a cell, `<` and `^` would merge it with the one beside or above it.
     */
    protected function escapeCell(string $cell): string
    {
        // Tags without an equivalent are only removed later.
        $text = trim($this->removeUnknownTags($cell));

        return $text === '<' || $text === '^' ? '\\' . $text : str_replace('|', '\\|', $cell);
    }

    protected function removeUnknownTags(string $text): string
    {
        // Remove any remaining BBCode closing tags [/tag]
        $text = preg_replace('/\[\/[a-z][a-z0-9]*\]/i', '', $text) ?? $text;

        // Remove remaining BBCode opening tags with = attribute [tag=value]
        return preg_replace('/\[[a-z][a-z0-9]*=[^\]]*\]/i', '', $text) ?? $text;
    }

    protected function cleanup(string $text): string
    {
        $text = $this->removeUnknownTags($text);

        // Normalize multiple blank lines
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        // Trim
        return trim($text) . "\n";
    }
}
