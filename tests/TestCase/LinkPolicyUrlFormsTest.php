<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\DjotConverter;
use Djot\Extension\ExternalLinksExtension;
use Djot\LinkPolicy;
use Djot\Profile;
use Djot\Test\HtmlDomTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * A browser takes many spellings for the same address, and a policy decides about the address.
 */
class LinkPolicyUrlFormsTest extends TestCase
{
    use HtmlDomTrait;

    /**
     * @return array<string, array{string}>
     */
    public static function otherHost(): array
    {
        return [
            'plain' => ['https://other.com/x'],
            'protocol-relative' => ['//other.com'],
            'more slashes' => ['///other.com'],
            'slash and backslash' => ['/\\other.com'],
            'backslash and slash' => ['\\/other.com'],
            'two backslashes' => ['\\\\other.com'],
            'tab between slashes' => ["/\t/other.com"],
            'control character between slashes' => ["/\x01/other.com"],
            'backslashes after the scheme' => ['https:\\\\other.com'],
            'three slashes after the scheme' => ['https:///other.com'],
            'one slash after the scheme' => ['https:/other.com'],
            'no slash after the scheme' => ['https:other.com'],
            'tab in the scheme' => ["ht\ttps://other.com"],
            'control character before the scheme' => ["\x01https://other.com"],
            'user name' => ['https://good.com@other.com'],
            'user name after a backslash' => ['http://other.com\\@good.com'],
            'backslashes and a user name' => ['http:\\\\other.com\\@good.com'],
            'port' => ['https://other.com:443/'],
            'good host in the query' => ['https://other.com?.good.com'],
            'good host in the fragment' => ['https://other.com#.good.com'],
            'final dot' => ['https://other.com.'],
            'upper case' => ['HTTPS://OTHER.COM'],
            'percent-encoded dot' => ['https://other%2ecom'],
            'percent-encoded letter' => ['https://oth%65r.com'],
            'full-width letters' => ['https://ｏｔｈｅｒ.com'],
            'ideographic full stop' => ['https://other。com'],
            'soft hyphen' => ["https://ot\u{AD}her.com"],
            'ftp' => ['ftp://other.com'],
            'websocket' => ['wss:other.com'],
            'another scheme' => ['foo://other.com'],
        ];
    }

    #[DataProvider('otherHost')]
    public function testOtherHostIsFound(string $url): void
    {
        $this->assertTrue(LinkPolicy::unrestricted()->isUrlAllowed($url));
        $this->assertFalse(LinkPolicy::internalOnly()->isUrlAllowed($url));
        $this->assertFalse(LinkPolicy::internalOnly()->isUrlAllowed($url, 'good.com'));
        $this->assertTrue(LinkPolicy::internalOnly()->isUrlAllowed($url, 'other.com'));
        $this->assertFalse(LinkPolicy::allowlist(['good.com'])->isUrlAllowed($url));
        $this->assertTrue(LinkPolicy::allowlist(['other.com'])->isUrlAllowed($url));
        $this->assertFalse(LinkPolicy::unrestricted()->setDeniedDomains(['other.com'])->isUrlAllowed($url));
        $this->assertTrue(LinkPolicy::unrestricted()->setDeniedDomains(['good.com'])->isUrlAllowed($url));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function relative(): array
    {
        return [
            'path' => ['/a//b'],
            'file' => ['page.html'],
            'colon in a path' => ['a/b:c'],
            'query' => ['?u=https://other.com'],
            'fragment' => ['#//other.com'],
            'backslash in a path' => ['/a\\b'],
            'letters of other scripts' => ['/größe/日本'],
        ];
    }

    #[DataProvider('relative')]
    public function testRelativeUrlsAreInternal(string $url): void
    {
        $this->assertTrue(LinkPolicy::internalOnly()->isUrlAllowed($url));
        $this->assertTrue(LinkPolicy::allowlist(['good.com'])->isUrlAllowed($url));
        $this->assertFalse(LinkPolicy::unrestricted()->setAllowInternal(false)->isUrlAllowed($url));
    }

    public function testUrlsWithoutAHostNeedTheirSchemeListed(): void
    {
        $this->assertTrue(LinkPolicy::unrestricted()->isUrlAllowed('sms:123'));
        $this->assertFalse(LinkPolicy::internalOnly()->isUrlAllowed('sms:123'));
        $this->assertFalse(LinkPolicy::allowlist(['good.com'])->isUrlAllowed('sms:123'));
        $this->assertTrue(LinkPolicy::internalOnly()->setAllowedSchemes(['sms'])->isUrlAllowed('sms:123'));
        $this->assertTrue(LinkPolicy::internalOnly()->isUrlAllowed('mailto:a@other.com'));
    }

    public function testDeniedSchemeIsFoundBehindControlCharacters(): void
    {
        $policy = LinkPolicy::unrestricted()->setDeniedSchemes(['ftp']);

        $this->assertFalse($policy->isUrlAllowed("\x02f\ttp://other.com"));
    }

    #[RequiresPhpExtension('intl')]
    public function testBothSpellingsOfAnInternationalNameMatch(): void
    {
        $this->assertTrue(LinkPolicy::allowlist(['münchen.de'])->isUrlAllowed('https://www.xn--mnchen-3ya.de'));
        $this->assertFalse(LinkPolicy::unrestricted()->setDeniedDomains(['xn--mnchen-3ya.de'])->isUrlAllowed('https://MÜNCHEN.de'));
        $this->assertFalse(LinkPolicy::unrestricted()->setDeniedDomains(['other.com'])->isUrlAllowed('https://ⓞther.com'));
    }

    #[RequiresPhpExtension('intl')]
    public function testSharpSIsALetterOfItsOwn(): void
    {
        $policy = LinkPolicy::allowlist(['faß.de']);

        $this->assertTrue($policy->isUrlAllowed('https://xn--fa-hia.de'));
        $this->assertTrue($policy->isUrlAllowed('https://FAß.de'));
        $this->assertFalse(LinkPolicy::unrestricted()->setDeniedDomains(['xn--fa-hia.de'])->isUrlAllowed('https://faß.de'));

        $converter = (new DjotConverter())->addExtension(new ExternalLinksExtension(['faß.de']));
        $this->assertStringNotContainsString('target', $converter->convert('[a](https://faß.de) [b](https://xn--fa-hia.de)'));
        $this->assertStringContainsString('target', $converter->convert('[a](https://fass.de)'));
    }

    public function testDifferentNamesStayDifferent(): void
    {
        $this->assertFalse(LinkPolicy::allowlist(['fass.de'])->isUrlAllowed('https://faß.de'));
        $this->assertFalse(LinkPolicy::allowlist(['faß.de'])->isUrlAllowed('https://fass.de'));
        $this->assertTrue(LinkPolicy::allowlist(['faß.de'])->isUrlAllowed('https://www.faß.de'));
        $this->assertTrue(LinkPolicy::unrestricted()->setDeniedDomains(['fass.de'])->isUrlAllowed('https://faß.de'));
        $this->assertFalse(LinkPolicy::allowlist(['ab.de'])->isUrlAllowed("https://a\u{200D}b.de"));
    }

    public function testLinksAndImagesOfADocument(): void
    {
        $converter = new DjotConverter(profile: Profile::full()->setLinkPolicy(LinkPolicy::allowlist(['good.com'])));
        $html = $converter->convert('[a](/\\\\other.com) ![b](https:\\\\\\\\other.com/b.png) [c][r] <https:///other.com> [d](https://good.com) [e](/x)' . "\n\n[r]: //other.com\n");

        $this->assertSame(['https://good.com', '/x'], array_map(static fn ($link) => $link->getAttribute('href'), $this->elements($html, 'a')));
        $this->assertSame([], $this->elements($html, 'img'));
    }
}
