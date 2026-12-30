<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Converter;

use Djot\Converter\MarkdownToDjot;
use Djot\DjotConverter;
use Djot\Extension\AutolinkExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MarkdownEmphasisTest extends TestCase
{
    #[DataProvider('provider')]
    public function testFollowsCommonMark(string $markdown, string $djot, string $html): void
    {
        $result = (new MarkdownToDjot())->convert($markdown);

        $this->assertSame($djot, $result);
        $this->assertSame('<p>' . $html . '</p>', trim((new DjotConverter())->convert($result)));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function provider(): array
    {
        return [
            'identifier' => ['A user_id_field update', 'A user\_id\_field update', 'A user_id_field update'],
            'one underscore has no partner' => ['the user_id field', 'the user_id field', 'the user_id field'],
            'double in a word' => ['a__b__c', 'a\_\_b\_\_c', 'a__b__c'],
            'at the end of a word' => ['FOO_BAR_', 'FOO\_BAR\_', 'FOO_BAR_'],
            'at the start of names' => ['foo._bar._baz', 'foo.\_bar.\_baz', 'foo._bar._baz'],
            'not ASCII' => ['ä_ö_ü', 'ä\_ö\_ü', 'ä_ö_ü'],
            'inside emphasis' => ['*foo_bar_x*', '_foo\_bar\_x_', '<em>foo_bar_x</em>'],
            'inside a tag' => ['<em>a_b</em>', '_a\_b_', '<em>a_b</em>'],
            'still emphasis' => ['_a_ __b__ (_c_)', '_a_ *b* (_c_)', '<em>a</em> <strong>b</strong> (<em>c</em>)'],
            'star in a word' => ['a*b*c', 'a_b_c', 'a<em>b</em>c'],
            'code, math and symbols' => ['`a_b_c` $x_1y_2$ :white_check_mark:', '`a_b_c` $`x_1y_2` :white_check_mark:', '<code>a_b_c</code> <span class="math inline">\(x_1y_2\)</span> :white_check_mark:'],
            'code tag' => ['<code>a_b_c</code>', '`a_b_c`', '<code>a_b_c</code>'],
            'autolink' => ['<https://x.y/a_b_c>', '<https://x.y/a_b_c>', '<a href="https://x.y/a_b_c">https://x.y/a_b_c</a>'],
            'bare URL' => ['See http://x.y/a_b_c.', 'See <http://x.y/a_b_c>.', 'See <a href="http://x.y/a_b_c">http://x.y/a_b_c</a>.'],
            'bare URL as link text' => ['[http://x.y/a_b_c](/u)', '[http://x.y/a\_b\_c](/u)', '<a href="/u">http://x.y/a_b_c</a>'],
            'strong around a linked URL' => ['__[a](http://x.y)__', '*[a](http://x.y)*', '<strong><a href="http://x.y">a</a></strong>'],
            'over a line' => ["*a\nb* **c\nd**", "_a\nb_ *c\nd*", "<em>a\nb</em> <strong>c\nd</strong>"],
            'character references' => ['&#42;x&#42;', '\*x\*', '*x*'],
            'closer without an opener' => ['*foo*bar*', '_foo_bar*', '<em>foo</em>bar*'],
            'uneven runs' => ['*gam**', '_gam_\*', '<em>gam</em>*'],
            'nested' => ['*a (*b*) c*', '_a ({_b_}) c_', '<em>a (<em>b</em>) c</em>'],
            'both' => ['***a***', '*_a_*', '<strong><em>a</em></strong>'],
            'multiple of three' => ['*foo**bar**baz*', '_foo*bar*baz_', '<em>foo<strong>bar</strong>baz</em>'],
        ];
    }

    public function testDoesNotLeaveItsBlock(): void
    {
        $converter = new MarkdownToDjot();

        $this->assertSame("- *a\n- b*\n", $converter->convert("- *a\n- b*\n"));
        $this->assertSame("*a\n\nb*\n", $converter->convert("*a\n\nb*\n"));
        $this->assertSame("| *a | b* |\n|---|---|\n", $converter->convert("| *a | b* |\n|---|---|\n"));
    }

    public function testReferenceLabelsStayFindable(): void
    {
        $html = (new DjotConverter())->convert((new MarkdownToDjot())->convert("[a_b_c] [x][d_e_f]\n\n[a_b_c]: /u\n[d_e_f]: /v\n"));

        $this->assertStringContainsString('<a href="/u">a_b_c</a> <a href="/v">x</a>', $html);
    }

    public function testBareUrlWorksWithTheAutolinkExtension(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new AutolinkExtension());

        $this->assertStringContainsString(
            '<a href="https://x.y/a_b_c">https://x.y/a_b_c</a>',
            $converter->convert((new MarkdownToDjot())->convert('https://x.y/a_b_c')),
        );
    }
}
