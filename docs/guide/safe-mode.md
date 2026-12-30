# Safe Mode

When processing untrusted user input, djot-php provides built-in XSS protection through Safe Mode.

## The Problem

By default, Djot allows several constructs that can be exploited for XSS attacks:

```djot
[Click me](javascript:alert('XSS'))

{onclick="alert('XSS')"}
This paragraph has an event handler.

```{=html}
<script>alert('XSS')</script>
```
```

## Enabling Safe Mode

Enable safe mode with sensible defaults:

```php
use Djot\DjotConverter;

$converter = new DjotConverter(safeMode: true);
$html = $converter->convert($userInput);
```

## What Safe Mode Blocks

| Threat | Default Mode | Safe Mode |
|--------|--------------|-----------|
| `javascript:` URLs | Allowed | Blocked |
| `vbscript:` URLs | Allowed | Blocked |
| `data:` URLs | Allowed | Blocked |
| `file:` URLs | Allowed | Blocked |
| Event handlers (`onclick`, etc.) | Allowed | Stripped |
| Raw HTML blocks | Allowed | Escaped |

Safe mode also normalizes URL schemes by stripping ASCII control characters and whitespace before comparison, preventing bypass attempts like `java\tscript:` or `java\x0bscript:`.

The attributes that the bundled extensions write (admonitions, tabs, code groups, Mermaid blocks, semantic spans) pass the same filter, including your own blocked attributes. If you write HTML in a render event listener, use `HtmlRenderer::renderAttributesExcluding($node, [...])` instead of printing `$node->getAttributes()`.

With custom schemes (`setAllowedSchemes()`, `setDangerousSchemes()`), the URL attributes `background`, `cite`, `href`, `longdesc`, `ping`, `src` and `srcset` are checked too, on every element.

In addition, djot-php escapes all rendered HTML attribute values in attribute context, so quotes inside link destinations, titles, image alt text, and code-block language info cannot break out into new HTML attributes.

## Strict Mode

For maximum protection, use strict mode:

```php
use Djot\DjotConverter;
use Djot\SafeMode;

$converter = new DjotConverter(safeMode: SafeMode::strict());
```

Strict mode additionally:
- Strips raw HTML entirely (instead of escaping)
- Blocks `style` attribute (prevents CSS-based attacks like `expression()`, `-moz-binding`)

## Markdown, Plain Text and ANSI Output

Safe mode also works with the Markdown renderer. Without it, raw HTML in the document goes into the Markdown as it is, and most Markdown readers pass it on.

```php
$converter = DjotConverter::markdown()->setSafeMode(true);
```

| Content | Without safe mode | Safe mode | Strict mode |
|---------|-------------------|-----------|-------------|
| Raw HTML block | Passed through | Code block | Removed |
| Raw inline HTML | Passed through | Inline code | Removed |
| Links and images with a blocked scheme | Emptied | Emptied, also for your own schemes | Same |
| Math that a reader without math could take as HTML, a link or a URL | Written as it is | Inline math with backticks: `` $`a<b`$ `` | Same |

Text is escaped in every mode. Node attributes are not written in Markdown, apart from titles.

The plain text and ANSI renderers have no safe mode, and `setSafeMode()` does nothing there. They write no HTML, remove control characters from the document text and leave out URLs with a dangerous scheme (`javascript`, `vbscript`, `data`, `file`); custom schemes of a `SafeMode` do not apply. The ANSI renderer shows raw blocks as dimmed text. Escape plain text before you put it into an HTML page.

## Custom Configuration

Configure Safe Mode for specific needs:

```php
use Djot\SafeMode;

$safeMode = SafeMode::defaults()
    // Only these URL schemes, besides relative URLs
    ->setAllowedSchemes(['https', 'mailto'])

    // Attributes to strip, besides everything that starts with "on"
    ->setBlockedAttributes(['srcdoc', 'formaction', 'style', 'id'])

    // How to handle raw HTML: escape, strip, or allow
    ->setRawHtmlMode(SafeMode::RAW_HTML_ESCAPE);

$converter = new DjotConverter(safeMode: $safeMode);
```

## Alternative: HTMLPurifier

For maximum control, combine djot-php with [HTMLPurifier](http://htmlpurifier.org/):

```php
use Djot\DjotConverter;

$converter = new DjotConverter();
$html = $converter->convert($userInput);

$config = HTMLPurifier_Config::createDefault();
$config->set('HTML.Allowed', 'p,br,strong,em,a[href],ul,ol,li,code,pre');
$config->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);

$purifier = new HTMLPurifier($config);
$safeHtml = $purifier->purify($html);
```

## Best Practices

1. **Always enable safe mode** for user-generated content
2. Use **strict mode** for comments and untrusted sources
3. Consider **HTMLPurifier** when you need fine-grained control
4. **Test your configuration** with known XSS payloads

## See Also

- [API Reference - SafeMode](/reference/api#safe-mode)
- [Profiles](./profiles) - Restrict features by context
