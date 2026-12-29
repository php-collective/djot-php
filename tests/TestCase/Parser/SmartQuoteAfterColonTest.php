<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Parser;

use Djot\DjotConverter;
use Djot\Extension\SmartQuotesExtension;
use Djot\Node\Block\Paragraph;
use Djot\Node\Inline\Span;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use Djot\Parser\InlineParser;
use Djot\Renderer\HtmlRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WeakReference;

/**
 * Cost and lifetime of the quote openers tracked for quotes after a colon.
 */
class SmartQuoteAfterColonTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function quoteRunProvider(): array
    {
        return [
            'closers over openers djot.js never stacks' => ['" ', 'b" '],
            'colon quotes over openers djot.js never stacks' => ['" ', 'x:" '],
            'colon quotes over openers inside emphasis' => ["_'a_ ", "x:' "],
            'colon quotes closing the opener they follow' => ['" ', '"a x:" '],
            'openers dropped by finished links' => ["'a [b 'c](url) ", 'x '],
        ];
    }

    #[DataProvider('quoteRunProvider')]
    public function testQuoteRunsScaleLinearly(string $opener, string $closer): void
    {
        // CPU time of this process: unlike wall time, it does not grow while other processes hold the CPU.
        // Repeated until it spans 20 ms, well above the clock's resolution, and averaged per conversion.
        $time = static function (string $source): float {
            $before = getrusage();
            $runs = 0;
            do {
                (new DjotConverter())->convert($source);
                $runs++;
                $after = getrusage();
                $elapsed = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) * 1e6
                    + $after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec'];
            } while ($elapsed < 20000);

            return $elapsed / $runs;
        };
        $small = str_repeat($opener, 500) . str_repeat($closer, 500);
        $large = str_repeat($opener, 8000) . str_repeat($closer, 8000);
        $time($small);
        $best = ['small' => INF, 'large' => INF];
        // Interleaved, so cache pressure from other work hits both sizes; the best run of each drops the rest.
        for ($run = 0; $run < 4; $run++) {
            $best['small'] = min($best['small'], $time($small), $time($small));
            $best['large'] = min($best['large'], $time($large));
        }

        // Sixteen times the input: linear work grows about 16x, quadratic work 256x.
        self::assertLessThan(64, $best['large'] / $best['small']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function surroundingQuoteProvider(): array
    {
        return [
            'closer after a slash' => ['Use "/usr/bin/" key:"value"', 'key:“value”'],
            'closer over an opener djot.js never stacks' => ['"The symbol " means inches" key:"value"', 'key:“value”'],
            'explicit pair' => ["{\"He said 'hello\"} X:' z'", '“He said ’hello” X:’ z’'],
            'explicit opener inside a closed pair' => ["\"a {'b\" \"c'} _d_ x:\"", 'x:”'],
            'table cell starting at its pipe' => ["|'Note:'|", '<td>’Note:’</td>'],
            'table cell starting after a space' => ["| 'Note:' |", '<td>‘Note:’</td>'],
            'table cell after its attributes and a space' => ["|{.x} 'Note:' |", '<td class="x">‘Note:’</td>'],
            'table cell with a continuation row elsewhere' => ["| 'Note:' | b |\n+ | c |", '<td>‘Note:’</td>'],
            'incomplete reference link' => ['["draft][ key:"value"', 'key:“value”'],
            'brackets before attributes that do not parse' => ['["a]{key:"value"', 'key:“value”'],
            'braced quote run keeping an explicit opener' => ["{''} \"a b'} x:\"hi\"", 'x:“hi”'],
            'braced quote run closing an outer quote' => ["'a \"b {''''} key:\"value\" c'", 'key:“value”'],
            'link left open before a later closer' => ['[draft]("open ]( key:"val"', 'key:“val”'],
            'link left open over repeated destinations' => ['[draft]("open ]( "open ]( key:"val"', 'key:“val”'],
            'link left open before a reference closer' => ['[a "b ]( "c ][ x:"v"', 'x:“v”'],
            'quote in a destination before the link opener' => ['_a [a "b [d] "d ](":"v\' end', ':“v’'],
            'destination bound to the inner bracket' => ['p [a "b [d] "d [d] c ]("e f:"v end', 'f:“v'],
            'reference bracket left open' => ['[a "b [ ][ c [d] "d ](d:"v"', 'd:“v'],
            'parenthesis outside a link destination' => ['[a "b ) x:"c"', 'x:”c'],
            'reference ended after a link destination' => ['[a ]( "b ][ "c ] x:"d"', 'x:“d”'],
            'quote closed inside a link left open' => ['"Read \'the [*note*\']( here:"', 'here:”'],
            'attributed link after a link left open' => ['"See [draft]( [link](url){.x} *Note*:"', '</strong>:”'],
            'image after a link left open' => ['"See [draft]( ![logo](url) *Note*:"', '</strong>:”'],
            'quote in a reference label' => ['"See [foo][12"] model:"wide" and more...', 'model:“wide”'],
            'literal reference brackets' => ['[a "b ][ x:"c"', 'x:“c”'],
            'literal footnote bracket' => ['[^a "b x:"c"', 'x:“c”'],
            'literal destination opener in plain text' => ['"a ](b x:"c"', 'x:“c”'],
            // A colon quote never rewrites a braced run, so these keep the heuristics.
            'braced run closing an outer quote' => ['a "b {"""""} x:"c x:"d e', '<p>a “b “”“”“ x:“c x:“d e</p>'],
            // A quote left open in a finished link or emphasis is a right quote, and the text after it reads on.
            'opener left open in a link after a colon apostrophe' => ["'Note:'s [trip 'round](url) isn't ready", '<p>‘Note:’s <a href="url">trip ’round</a> isn’t ready</p>'],
            'opener left open in emphasis before a contraction' => ["'Note:'s _trip 'round_ don't 'q'", '<p>‘Note:’s <em>trip ’round</em> don’t ‘q’</p>'],
            'quote right after an emphasis delimiter' => ["'Note:'s _'a's_", '<p>‘Note:’s <em>’a’s</em></p>'],
            'apostrophe after a dash in the region a colon quote closed' => ["'Note:'s clear—'round here, it's a warning.", '<p>‘Note:’s clear—’round here, it’s a warning.</p>'],
            'colon quotes left open in emphasis' => ["*'a 'b:' c:'*", '<p><strong>’a ‘b:’ c:’</strong></p>'],
            'opener in a link holding a bracket' => ["p [a 'b [d] 'c ](x) 'c x:'v'", '<a href="x">a ‘b [d] ’c </a> ‘c x:’v’'],
            // The colon rule changes only its own pair: the quotes after it keep the heuristics' glyphs.
            'dash quote after a colon apostrophe and a digit quote' => ["'Note:'s '90s tracks—'round here, we're fans.", '<p>‘Note:’s ’90s tracks—’round here, we’re fans.</p>'],
            'dash quote after emphasis that follows a colon pair' => ["key:\"value\" _'round_—'round here, it's fine.", '<p>key:“value” <em>‘round</em>—’round here, it’s fine.</p>'],
            // Markup between the opener and the colon quote may pair differently in djot.js, so the heuristics keep both.
            'emphasis left open after a quote in an attribute payload' => ['foo{title="t"} _12"_ key:"value"', '_12“_ key:“value”'],
            'emphasis left open after a quote in an autolink' => ['<http://x"y> _12"_ key:"value"', '_12“_ key:“value”'],
            'emphasis left open after a quote in a link destination' => ['[a](u"b) _12"_ key:"value"', '_12“_ key:“value”'],
            'emphasis left open after a quote in a reference label' => ['[a][b"c] _12"_ key:"value"', '_12“_ key:“value”'],
            'quote in an email djot.js reads as an autolink' => ['<a"b@x.y> _a"_ key:"value"', '_a”_ key:“value”'],
            'quote before literal braces' => ['![x"y](u) {_a"_} a:""b "w"', '{_a“_} a:““b “w”'],
            // The span is parsed once as an image candidate and again as a span.
            'span after an exclamation mark' => ['!["Note:" and "Tip:"]{.x}', '“Note:” and “Tip:”'],
            'braced run leaving several openers' => ['a "b {""""""} x:"c x:"d x:"e f', '<p>a “b “”“”“” x:“c x:“d x:“e f</p>'],
        ];
    }

    /**
     * Quotes outside the rule keep their glyphs, and the rule does not read their direction as djot.js's.
     */
    #[DataProvider('surroundingQuoteProvider')]
    public function testColonQuotesFollowDjotJsAroundOtherQuotes(string $source, string $expected): void
    {
        self::assertStringContainsString($expected, (new DjotConverter())->convert($source));
    }

    public function testIncompleteReferenceLinkWithCustomPatterns(): void
    {
        // Custom patterns turn off the bulk text scan, so `]` goes through the per-character path.
        $converter = new DjotConverter();
        $converter->getParser()->getInlineParser()->addInlinePattern('/@never@/', static fn (): Text => new Text(''));

        self::assertStringContainsString('key:“value”', $converter->convert('["draft][ key:"value"'));
    }

    public function testColonQuoteDoesNotIndexEveryBracket(): void
    {
        $peak = static function (string $source): int {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            (new DjotConverter())->convert($source);

            return memory_get_peak_usage() - $before;
        };
        $brackets = str_repeat(']', 1000000);

        // The quotes switch on the djot.js model; it must not hold an entry per bracket.
        self::assertLessThan(2, $peak('Title: "Note:" ' . $brackets) / $peak('Title: Note ' . $brackets));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function patternCallbackProvider(): array
    {
        return [
            'outer quotes around the callback' => ['key:"\'123 @inner', 'inner', "<p>key:“’123 <span>inner</span></p>\n"],
            'colon quote in the callback' => ['Test @inner', "'Note:'", "<p>Test <span>‘Note:’</span></p>\n"],
            'two colon quotes in the callback' => ['Test @inner', "'Hello:' was 'Tip:'", "<p>Test <span>‘Hello:’ was ‘Tip:’</span></p>\n"],
            'quotes on both sides of the callback' => ["'Note:' @inner 'word'", 'hello', "<p>‘Note:’ <span>hello</span> ’word’</p>\n"],
        ];
    }

    #[DataProvider('patternCallbackProvider')]
    public function testParseFromAPatternCallbackKeepsTheOuterQuotes(string $source, string $inner, string $html): void
    {
        $converter = new DjotConverter();
        $converter->getParser()->getInlineParser()->addInlinePattern(
            '/@inner/',
            static function (string $match, array $groups, InlineParser $parser) use ($inner): Span {
                $span = new Span();
                $parser->parse($span, $inner);

                return $span;
            },
        );

        self::assertSame($html, $converter->convert($source));
        // A nested parse reads its text like the same text written as a span.
        self::assertSame($html, (new DjotConverter())->convert(str_replace('@inner', '[' . $inner . ']{}', $source)));
    }

    public function testFastLayoutAndParserAgreeOnColonQuotes(): void
    {
        // Eligible for the fast layout: without its colon guard it renders `key:“d”` here.
        $source = "a \" b\"c key:\"d\"\n";
        $layout = (new DjotConverter())->convert($source);

        self::assertSame((new DjotConverter(parser: new BlockParser()))->convert($source), $layout);
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function bracketRunProvider(): array
    {
        return [
            'text runs after a literal bracket' => ['[', 'a.', 80000],
            'repeated link destinations' => ['[a "b ', '](  "c x:"d ', 20000],
            'parentheses in a link destination' => ['[a "b ](', '( "c ) x:"d ', 20000],
            'reference closers after a link destination' => ['[a "b ](', '[d] "c ][ x:"d ', 20000],
        ];
    }

    #[DataProvider('bracketRunProvider')]
    public function testTextRunsAfterALiteralBracketScaleLinearly(string $prefix, string $run, int $bytes): void
    {
        $time = static function (int $bytes, int $runs) use ($prefix, $run): float {
            $source = $prefix . str_repeat($run, intdiv($bytes, strlen($run)));
            $best = INF;
            for ($attempt = 0; $attempt < $runs; $attempt++) {
                gc_collect_cycles();
                $start = hrtime(true);
                (new DjotConverter())->convert($source);
                $best = min($best, hrtime(true) - $start);
            }

            return (float)$best;
        };
        $time(intdiv($bytes, 8), 1);
        $small = $time($bytes, 3);
        $large = $time($bytes * 8, 3);

        // Eight times the input: linear work grows about 8x (more with memory effects); a rescan of the rest of the text grows 60x.
        self::assertLessThan(24, $large / $small);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function bracedRunSizeProvider(): array
    {
        return ['50k' => [50000], '100k' => [100000], '200k' => [200000]];
    }

    #[DataProvider('bracedRunSizeProvider')]
    public function testBracedQuoteRunsCostAboutAsMuchAsOtherBracedRuns(int $length): void
    {
        $measure = static function (string $source): array {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $best = INF;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $start = hrtime(true);
                (new DjotConverter())->convert($source);
                $best = min($best, hrtime(true) - $start);
            }

            return [(float)$best, memory_get_peak_usage() - $before];
        };
        $hyphens = $measure('key:"v" x {' . str_repeat('-', $length) . '} text');
        $quotes = $measure('key:"v" x {' . str_repeat('"', $length) . '} text');

        // An object per quote in the run costs ten times the time and memory and more.
        self::assertLessThan(3, $quotes[0] / $hyphens[0]);
        self::assertLessThan(8, $quotes[1] / max($hyphens[1], 1));
    }

    public function testParseKeepsItsSignatureForSubclasses(): void
    {
        $parser = new class (new BlockParser()) extends InlineParser {
            public function parse(
                Node $parent,
                string $text,
                int $sourceLine = 0,
                ?array $sourceLineMap = null,
                ?int $sourceColumn = null,
                bool $endsLine = true,
                ?array $segmentBreaks = null,
            ): void {
                parent::parse($parent, $text, $sourceLine, $sourceLineMap, $sourceColumn, $endsLine, $segmentBreaks);
            }
        };
        $paragraph = new Paragraph();
        $parser->parse($paragraph, 'key:"value"');

        $this->assertStringContainsString('key:“value”', (new HtmlRenderer())->renderNodeFragment($paragraph));
    }

    public function testTableCellQuoteContextEndsWithTheCell(): void
    {
        $blockParser = new class extends BlockParser {
            public function __construct()
            {
                parent::__construct();
                // Renders cells itself and never reaches the fragment parser that reads the cell context.
                $this->inlineParser = new class ($this) extends InlineParser {
                    public function parse(
                        Node $parent,
                        string $text,
                        int $sourceLine = 0,
                        ?array $sourceLineMap = null,
                        ?int $sourceColumn = null,
                        bool $endsLine = true,
                        ?array $segmentBreaks = null,
                    ): void {
                        if ($text === '_cell_') {
                            $parent->appendChild(new Text($text));

                            return;
                        }
                        parent::parse($parent, $text, $sourceLine, $sourceLineMap, $sourceColumn, $endsLine, $segmentBreaks);
                    }
                };
            }
        };
        $document = $blockParser->parse("|_cell_|\n\n'Note:'");

        $this->assertStringContainsString('<p>‘Note:’</p>', (new HtmlRenderer())->render($document));
    }

    public function testQuoteContextComesFromTheTextASubclassParses(): void
    {
        $blockParser = new class extends BlockParser {
            public function __construct()
            {
                parent::__construct();
                $this->inlineParser = new class ($this) extends InlineParser {
                    protected function parseInlines(Node $parent, string $text, int $origin = 0): void
                    {
                        parent::parseInlines($parent, str_replace(':custom: ', '', $text), $origin);
                    }
                };
            }
        };
        $html = (new HtmlRenderer())->render($blockParser->parse(":custom: Example 'word' and `key:\"v\"`"));

        $this->assertSame("<p>Example ‘word’ and <code>key:\"v\"</code></p>\n", $html);
    }

    public function testNestedParseBeforeTheOuterTextKeepsTheQuoteModel(): void
    {
        $blockParser = new class extends BlockParser {
            public function __construct()
            {
                parent::__construct();
                $this->inlineParser = new class ($this) extends InlineParser {
                    protected function parseInlines(Node $parent, string $text, int $origin = 0): void
                    {
                        if (str_starts_with($text, '@literal ')) {
                            $span = new Span();
                            $this->parse($span, '_test_');
                            $parent->appendChild($span);
                            $text = substr($text, 9);
                        }
                        parent::parseInlines($parent, $text, $origin);
                    }
                };
                $this->inlineParser->addInlinePattern('/@outer/', static function (string $match, array $groups, InlineParser $parser): Span {
                    $span = new Span();
                    $parser->parse($span, '@literal "Note:"');

                    return $span;
                });
            }
        };
        $html = (new HtmlRenderer())->render($blockParser->parse('x @outer'));

        $this->assertSame("<p>x <span><span><em>test</em></span>“Note:”</span></p>\n", $html);
    }

    public function testParsedDocumentIsNotRetainedByTheParser(): void
    {
        $converter = new DjotConverter();
        $converter->getParser()->getInlineParser()->addInlinePattern(
            '/@inner/',
            static function (string $match, array $groups, InlineParser $parser): Span {
                $span = new Span();
                $parser->parse($span, "'hello");

                return $span;
            },
        );
        foreach (["\"a\" key:\"b\" 'c' x:'d'\n", "'a key:\"b @inner 'c \"d\n"] as $source) {
            $document = $converter->parse($source);
            $reference = WeakReference::create($document);
            unset($document);
            gc_collect_cycles();

            self::assertNull($reference->get(), $source);
        }
    }

    public function testThrowingParseDoesNotKeepItsParagraph(): void
    {
        $parser = new InlineParser(new BlockParser());
        $parser->addInlinePattern('/@fail/', static function (): never {
            throw new RuntimeException('fail');
        });
        $paragraph = new Paragraph();
        try {
            $parser->parse($paragraph, 'Here is "Note:" @fail');
            self::fail('The callback throws.');
        } catch (RuntimeException) {
        }
        $reference = WeakReference::create($paragraph);
        unset($paragraph);
        gc_collect_cycles();

        self::assertNull($reference->get());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function localeProvider(): array
    {
        return [
            // English glyphs: quotes after a colon follow djot.js.
            'en code span next to emphasis quotes' => ['en', "_'quoted'_ and `{\"a\":\"b\"}`", "<p><em>‘quoted’</em> and <code>{\"a\":\"b\"}</code></p>\n"],
            'en autolink next to emphasis quotes' => ['en', "_'quoted'_ and <http://x.y/a:\"b>", "<p><em>‘quoted’</em> and <a href=\"http://x.y/a:&quot;b\">http://x.y/a:\"b</a></p>\n"],
            'en link destination next to emphasis quotes' => ['en', "_'quoted'_ and [l](http://x.y/a:'b)", "<p><em>‘quoted’</em> and <a href=\"http://x.y/a:'b\">l</a></p>\n"],
            'en balanced destination next to emphasis quotes' => ['en', "_'quoted'_ and [l](http://x.y/a(b)/a:'b)", "<p><em>‘quoted’</em> and <a href=\"http://x.y/a(b)/a:'b\">l</a></p>\n"],
            'en attribute value next to emphasis quotes' => ['en', "_'quoted'_ and foo{title=\"about:'me'\"}", "<p><em>‘quoted’</em> and <span title=\"about:'me'\">foo</span></p>\n"],
            'en math next to emphasis quotes' => ['en', "_'quoted'_ and \$`a:'b`", "<p><em>‘quoted’</em> and <span class=\"math inline\">\\(a:'b\\)</span></p>\n"],
            'en colon apostrophe partner' => ['en', "key:'value' x", "<p>key:’value’ x</p>\n"],
            'en digit run' => ['en', "key:''123'", "<p>key:’’123’</p>\n"],
            'en elision run' => ['en', "key:''tis x'", "<p>key:’’tis x’</p>\n"],
            'en contraction after a colon apostrophe' => ['en', "key:'can't'", "<p>key:’can’t’</p>\n"],
            'en emphasis quotes before a colon quote' => ['en', "_'quoted'_ and key:'v'", "<p><em>‘quoted’</em> and key:’v’</p>\n"],
            'en colon quote closing an elision opener' => ['en', "'tis k:'v' 'z'", "<p>‘tis k:’v’ ‘z’</p>\n"],
            'en contraction after a colon closer' => ['en', "'Note:' et 'l'été'", "<p>‘Note:’ et ’l’été’</p>\n"],
            'en contraction after an enclosed opener' => ['en', "_a 'b_ k:'can't'", "<p><em>a ‘b</em> k:’can’t’</p>\n"],
            'en contraction after a colon quote and an enclosed opener' => ['en', "k:'v' _a 'b_ x:'can't'", "<p>k:’v’ <em>a ‘b</em> x:’can’t’</p>\n"],
            'en closer of an opener the heuristics made an apostrophe' => ['en', "a:'' and 'quoted' can't", "<p>a:’‘ and ’quoted’ can’t</p>\n"],
            'en colon closer after a closed opener' => ['en', "'This is *important*:'", "<p>‘This is <strong>important</strong>:’</p>\n"],
            'en contraction exposing a colon apostrophe' => ['en', "key:''don't panic'", "<p>key:’‘don’t panic’</p>\n"],
            // Other glyphs: every quote renders as the heuristics alone render it.
            'de colon apostrophe partner' => ['de', "key:'value' x", "<p>key:‚value‘ x</p>\n"],
            'fr colon apostrophe partner' => ['fr', "key:'value' x", "<p>key:‹\u{00A0}value\u{00A0}› x</p>\n"],
            'de digit run' => ['de', "key:''123'", "<p>key:‚’123‘</p>\n"],
            'fr digit run' => ['fr', "key:''123'", "<p>key:‹\u{00A0}’123\u{00A0}›</p>\n"],
            'de elision run' => ['de', "key:''tis x'", "<p>key:‚’tis x‘</p>\n"],
            'fr elision run' => ['fr', "key:''tis x'", "<p>key:‹\u{00A0}’tis x\u{00A0}›</p>\n"],
            'de code span next to emphasis quotes' => ['de', "_'quoted'_ and `{\"a\":\"b\"}`", "<p><em>‚quoted‘</em> and <code>{\"a\":\"b\"}</code></p>\n"],
            'fr code span next to emphasis quotes' => ['fr', "_'quoted'_ and `{\"a\":\"b\"}`", "<p><em>‹\u{00A0}quoted\u{00A0}›</em> and <code>{\"a\":\"b\"}</code></p>\n"],
            'de autolink next to emphasis quotes' => ['de', "_'quoted'_ and <http://x.y/a:\"b>", "<p><em>‚quoted‘</em> and <a href=\"http://x.y/a:&quot;b\">http://x.y/a:\"b</a></p>\n"],
            'fr autolink next to emphasis quotes' => ['fr', "_'quoted'_ and <http://x.y/a:\"b>", "<p><em>‹\u{00A0}quoted\u{00A0}›</em> and <a href=\"http://x.y/a:&quot;b\">http://x.y/a:\"b</a></p>\n"],
            'de link destination next to emphasis quotes' => ['de', "_'quoted'_ and [l](http://x.y/a:'b)", "<p><em>‚quoted‘</em> and <a href=\"http://x.y/a:'b\">l</a></p>\n"],
            'fr link destination next to emphasis quotes' => ['fr', "_'quoted'_ and [l](http://x.y/a:'b)", "<p><em>‹\u{00A0}quoted\u{00A0}›</em> and <a href=\"http://x.y/a:'b\">l</a></p>\n"],
            'de balanced destination next to emphasis quotes' => ['de', "_'quoted'_ and [l](http://x.y/a(b)/a:'b)", "<p><em>‚quoted‘</em> and <a href=\"http://x.y/a(b)/a:'b\">l</a></p>\n"],
            'fr balanced destination next to emphasis quotes' => ['fr', "_'quoted'_ and [l](http://x.y/a(b)/a:'b)", "<p><em>‹\u{00A0}quoted\u{00A0}›</em> and <a href=\"http://x.y/a(b)/a:'b\">l</a></p>\n"],
            'de attribute value next to emphasis quotes' => ['de', "_'quoted'_ and foo{title=\"about:'me'\"}", "<p><em>‚quoted‘</em> and <span title=\"about:'me'\">foo</span></p>\n"],
            'fr attribute value next to emphasis quotes' => ['fr', "_'quoted'_ and foo{title=\"about:'me'\"}", "<p><em>‹\u{00A0}quoted\u{00A0}›</em> and <span title=\"about:'me'\">foo</span></p>\n"],
            'de math next to emphasis quotes' => ['de', "_'quoted'_ and \$`a:'b`", "<p><em>‚quoted‘</em> and <span class=\"math inline\">\\(a:'b\\)</span></p>\n"],
            'fr math next to emphasis quotes' => ['fr', "_'quoted'_ and \$`a:'b`", "<p><em>‹\u{00A0}quoted\u{00A0}›</em> and <span class=\"math inline\">\\(a:'b\\)</span></p>\n"],
            'de contraction after a colon apostrophe' => ['de', "key:'can't'", "<p>key:‚can’t‘</p>\n"],
            'fr contraction after a colon apostrophe' => ['fr', "key:'can't'", "<p>key:‹\u{00A0}can’t\u{00A0}›</p>\n"],
            'de emphasis quotes before a colon quote' => ['de', "_'quoted'_ and key:'v'", "<p><em>‚quoted‘</em> and key:‚v‘</p>\n"],
            'fr emphasis quotes before a colon quote' => ['fr', "_'quoted'_ and key:'v'", "<p><em>‹\u{00A0}quoted\u{00A0}›</em> and key:‹\u{00A0}v\u{00A0}›</p>\n"],
            'de colon quote closing an elision opener' => ['de', "'tis k:'v' 'z'", "<p>’tis k:‚v‘ ‚z‘</p>\n"],
            'fr colon quote closing an elision opener' => ['fr', "'tis k:'v' 'z'", "<p>’tis k:‹\u{00A0}v\u{00A0}› ‹\u{00A0}z\u{00A0}›</p>\n"],
            'de contraction after a colon closer' => ['de', "'Note:' et 'l'été'", "<p>‚Note:‚ et ’l’été‘</p>\n"],
            'fr contraction after a colon closer' => ['fr', "'Note:' et 'l'été'", "<p>‹\u{00A0}Note:‹\u{00A0} et ’l’été\u{00A0}›</p>\n"],
            'de contraction after an enclosed opener' => ['de', "_a 'b_ k:'can't'", "<p><em>a ‚b</em> k:’can’t‘</p>\n"],
            'fr contraction after an enclosed opener' => ['fr', "_a 'b_ k:'can't'", "<p><em>a ‹\u{00A0}b</em> k:’can’t\u{00A0}›</p>\n"],
            'de contraction after a colon quote and an enclosed opener' => ['de', "k:'v' _a 'b_ x:'can't'", "<p>k:‚v‘ <em>a ‚b</em> x:’can’t‘</p>\n"],
            'fr contraction after a colon quote and an enclosed opener' => ['fr', "k:'v' _a 'b_ x:'can't'", "<p>k:‹\u{00A0}v\u{00A0}› <em>a ‹\u{00A0}b</em> x:’can’t\u{00A0}›</p>\n"],
            'de closer of an opener the heuristics made an apostrophe' => ['de', "a:'' and 'quoted' can't", "<p>a:‚‚ and ’quoted‘ can’t</p>\n"],
            'fr closer of an opener the heuristics made an apostrophe' => ['fr', "a:'' and 'quoted' can't", "<p>a:‹\u{00A0}‹\u{00A0} and ’quoted\u{00A0}› can’t</p>\n"],
            'de colon closer after a closed opener' => ['de', "'This is *important*:'", "<p>‚This is <strong>important</strong>:‘</p>\n"],
            'fr colon closer after a closed opener' => ['fr', "'This is *important*:'", "<p>‹\u{00A0}This is <strong>important</strong>:\u{00A0}›</p>\n"],
            'de contraction exposing a colon apostrophe' => ['de', "key:''don't panic'", "<p>key:‚‚don’t panic‘</p>\n"],
            'fr contraction exposing a colon apostrophe' => ['fr', "key:''don't panic'", "<p>key:‹\u{00A0}‹\u{00A0}don’t panic\u{00A0}›</p>\n"],
        ];
    }

    /**
     * The djot.js model runs with English glyphs only; other locales render exactly as the heuristics alone.
     */
    #[DataProvider('localeProvider')]
    public function testQuotesAfterAColonPerLocale(string $locale, string $source, string $html): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new SmartQuotesExtension(locale: $locale));

        self::assertSame($html, $converter->convert($source));
    }

    public function testNestedParseNeedsNoCloneOfTheParser(): void
    {
        $parser = new class (new BlockParser()) extends InlineParser {
            private function __clone(): void
            {
            }
        };
        $parser->addInlinePattern('/@inner/', static function (string $match, array $groups, InlineParser $parser): Span {
            $span = new Span();
            $parser->parse($span, 'inner');

            return $span;
        });
        $paragraph = new Paragraph();
        $parser->parse($paragraph, 'a @inner');

        $this->assertStringContainsString('<span>inner</span>', (new HtmlRenderer())->renderNodeFragment($paragraph));
    }
}
