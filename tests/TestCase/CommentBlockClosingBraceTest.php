<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A multi-line `{%` comment block ends at the `}` that ends it as an attribute block, as in djot.js. Expected output is djot.js output.
 */
class CommentBlockClosingBraceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function djotJsCases(): array
    {
        return [
            'bare brace before a later comment' => [
                "{% first\n  end}\n  visible\n  {% second %}\n",
                "<p>visible\n</p>\n",
            ],
            'bare brace ends the comment' => [
                "{% a\n  b}\nx\n",
                "<p>x</p>\n",
            ],
            'brace inside quotes in the comment' => [
                "{% a\n  \"b}\" %}\nx\n",
                "<p>x</p>\n",
            ],
            'continuation not indented past the opener' => [
                "  {% a\n  b}\nx\n",
                "<p>{% a\nb}\nx</p>\n",
            ],
            'attributes after a multi-line comment' => [
                "{% a\n  b % .c}\nx\n",
                "<p class=\"c\">x</p>\n",
            ],
            'text the attribute grammar rejects' => [
                "{% a\n  100% done %}\nx\n",
                "<p>{% a\n100% done %}\nx</p>\n",
            ],
            'quoted value continued after a comment' => [
                "{% a\n  b % title=\"both\n  lines\"}\nx\n",
                "<p title=\"both lines\">x</p>\n",
            ],
            'quoted brace after a comment on the first line' => [
                "{% a % title=\"}\"\n  .c}\nx\n",
                "<p title=\"}\" class=\"c\">x</p>\n",
            ],
            'trailing space before a quoted line break' => [
                "{% note\n  % title=\"one \n   two\"}\nx\n",
                "<p title=\"one two\">x</p>\n",
            ],
            'percent brace closer' => [
                "{% a\n  b %}\nx\n",
                "<p>x</p>\n",
            ],
        ];
    }

    public function testRejectedCommentBlockIsNoUnclosedComment(): void
    {
        $converter = new DjotConverter(strict: true);

        $this->assertSame("<p>{% a\n100% done %}\nx</p>\n", $converter->convert("{% a\n  100% done %}\nx\n"));
        $this->assertSame("<p>{% a\nb %}\nx</p>\n", $converter->convert("  {% a\n  b %}\nx\n"));
    }

    public function testUnreadableAttributesAfterACommentStayText(): void
    {
        $converter = new DjotConverter();

        $this->assertSame(
            "<p>{% note\n% lang=en\u{00A0}.c}\nx</p>\n",
            $converter->convert("{% note\n  % lang=en\u{00A0}.c}\nx\n"),
        );
        $this->assertSame(
            "<p>{% note\n% .good lang=en\u{00A0}.more}\nx</p>\n",
            $converter->convert("{% note\n  % .good lang=en\u{00A0}.more}\nx\n"),
        );
    }

    #[DataProvider('djotJsCases')]
    public function testMatchesDjotJs(string $source, string $expected): void
    {
        $this->assertSame($expected, (new DjotConverter())->convert($source));
    }
}
