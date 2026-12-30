<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Extension;

use Djot\DjotConverter;
use Djot\Extension\ExternalLinksExtension;
use Djot\LinkPolicy;
use Djot\Profile;
use Djot\Test\HtmlDomTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExternalLinksExtensionTest extends TestCase
{
    use HtmlDomTrait;

    public function testExternalLinkGetsTargetAndRel(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new ExternalLinksExtension());

        $html = $converter->convert('[Example](https://example.com)');

        $this->assertStringContainsString('target="_blank"', $html);
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
    }

    public function testInternalLinkUnchanged(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new ExternalLinksExtension());

        $html = $converter->convert('[Home](/home)');

        $this->assertStringNotContainsString('target=', $html);
        $this->assertStringNotContainsString('rel=', $html);
    }

    public function testInternalHostsExcluded(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new ExternalLinksExtension(
            internalHosts: ['example.com', 'www.example.com'],
        ));

        $html = $converter->convert('[Example](https://example.com/page)');

        $this->assertStringNotContainsString('target=', $html);
        $this->assertStringNotContainsString('rel=', $html);
    }

    public function testCustomTargetAndRel(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new ExternalLinksExtension(
            target: '_self',
            rel: 'external',
        ));

        $html = $converter->convert('[Example](https://example.com)');

        $this->assertStringContainsString('target="_self"', $html);
        $this->assertStringContainsString('rel="external"', $html);
    }

    public function testNofollow(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new ExternalLinksExtension(
            nofollow: true,
        ));

        $html = $converter->convert('[Example](https://example.com)');

        $this->assertStringContainsString('nofollow', $html);
    }

    public function testHttpAndHttpsLinks(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new ExternalLinksExtension());

        $httpHtml = $converter->convert('[HTTP](http://example.com)');
        $httpsHtml = $converter->convert('[HTTPS](https://example.com)');

        $this->assertStringContainsString('target="_blank"', $httpHtml);
        $this->assertStringContainsString('target="_blank"', $httpsHtml);
    }

    public function testMailtoLinkUnchanged(): void
    {
        $converter = new DjotConverter();
        $converter->addExtension(new ExternalLinksExtension());

        $html = $converter->convert('[Email](mailto:test@example.com)');

        $this->assertStringNotContainsString('target=', $html);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function relValues(): array
    {
        return [
            'link policy' => ['[x](https://a.b)', 'noopener noreferrer nofollow ugc'],
            'author value' => ['[x](https://a.b){rel="me noopener"}', 'noopener noreferrer me nofollow ugc'],
            'opener' => ['[x](https://a.b){rel=opener}', 'noopener noreferrer nofollow ugc'],
            'upper case' => ['[x](https://a.b){REL="me" TARGET=_self}', 'noopener noreferrer me nofollow ugc'],
            'two spellings' => ['[x](https://a.b){rel=a target=_self REL="me" Target=_top}', 'noopener noreferrer me nofollow ugc'],
            'backslashes' => ['[x](https:\\\\\\\\a.b)', 'noopener noreferrer nofollow ugc'],
            'internal host as user name' => ['[x](https://a.b\\\\@good.com)', 'noopener noreferrer nofollow ugc'],
        ];
    }

    #[DataProvider('relValues')]
    public function testOtherRelValuesAreKept(string $djot, string $rel): void
    {
        $policy = LinkPolicy::unrestricted()->setRelAttributes(['nofollow', 'ugc']);
        $converter = new DjotConverter(profile: Profile::full()->setLinkPolicy($policy));
        $converter->addExtension(new ExternalLinksExtension(['good.com']));

        $links = $this->elements($converter->convert($djot), 'a');

        $this->assertCount(1, $links);
        $this->assertSame($rel, $links[0]->getAttribute('rel'));
        $this->assertSame('_blank', $links[0]->getAttribute('target'));
    }

    public function testLinkPolicyRelWinsOverOtherSpellings(): void
    {
        $converter = new DjotConverter(profile: Profile::comment());

        $links = $this->elements($converter->convert('[x](https://a.b){rel=a REL=b}'), 'a');

        $this->assertSame('b nofollow ugc', $links[0]->getAttribute('rel'));
    }
}
