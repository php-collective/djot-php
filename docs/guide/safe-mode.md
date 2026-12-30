# Safe Mode

When processing untrusted user input, djot-php provides built-in XSS protection through Safe Mode.

## The Problem

By default, Djot passes raw HTML through, which can be exploited for XSS attacks:

````djot
``` =html
<script>alert('XSS')</script>
```
````

## Enabling Safe Mode

Enable safe mode with sensible defaults:

```php
use Djot\DjotConverter;

$converter = new DjotConverter(safeMode: true);
$html = $converter->convert($userInput);
```

## What Safe Mode Blocks

The HTML renderer always blocks dangerous URLs and event handlers. Safe mode adds the handling of raw HTML, and lets you change the lists.

| Threat | Default Mode | Safe Mode |
|--------|--------------|-----------|
| `javascript:`, `vbscript:`, `data:` and `file:` URLs | Blocked | Blocked, list can be extended |
| Event handlers (`onclick`, etc.), `srcdoc`, `formaction` | Stripped | Stripped, list can be extended |
| Raw HTML | Allowed | Escaped |

URL schemes are normalized by stripping ASCII control characters and whitespace before comparison, preventing bypass attempts like `java\tscript:` or `java\x0bscript:`.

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

## Custom Configuration

Configure Safe Mode for specific needs:

```php
use Djot\DjotConverter;
use Djot\SafeMode;

$safeMode = SafeMode::defaults()
    // Block one more URL scheme
    ->addDangerousScheme('ftp')
    // Attributes to strip, besides those that start with `on`
    ->setBlockedAttributes(['srcdoc', 'formaction', 'style'])
    // RAW_HTML_ESCAPE, RAW_HTML_STRIP or RAW_HTML_ALLOW
    ->setRawHtmlMode(SafeMode::RAW_HTML_STRIP);

$converter = new DjotConverter(safeMode: $safeMode);
```

To allow only some URL schemes, use `setAllowedSchemes(['https', 'mailto'])`.

## Output Limits

Repeated references to one long definition could make a small document grow to hundreds of megabytes. Two limits prevent this, with and without safe mode. Normal documents do not reach them.

| Definition | Limit for all copies together | After that |
|------------|-------------------------------|------------|
| Abbreviation | 1 MB, or 8 times the source if that is more | Plain text without `<abbr>` |
| Reference link or image (URL and attributes) | 10 MB, or 16 times the source if that is more | A link without `href`, as for an undefined reference, and a parse warning |

`HeadingReferenceExtension` uses the reference limit for long heading ids. After that, `[[Heading]]` stays as text.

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
