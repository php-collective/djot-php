# Upgrade Guide

## Unreleased

### Behavior changes: filters cover more output

Safe mode:

- Attributes on admonitions, tabs, code groups, Mermaid blocks and semantic spans go through the same filter as all other attributes. Event handlers, `srcdoc`, `formaction` and URLs with a blocked scheme are gone from them. Strict mode also removes `style`.
- Attribute names you block with `SafeMode::setBlockedAttributes()` match in any letter case, also for attributes an extension builds itself.
- Safe mode works with `MarkdownRenderer`: raw HTML is written as code, or removed in strict mode, and math that could be read as a tag, link or URL is written as `` $`a<b`$ ``. Display math becomes inline math in that case. `new DjotConverter(renderer: $renderer, safeMode: true)` used to ignore `safeMode`. It now applies it to an `HtmlRenderer` or `MarkdownRenderer`.
- `bin/djot --safe` applies to `--format markdown`.

Profiles and link policies:

- Table captions are filtered like other content. If you allow only some node types, add `caption` to keep captions. When a table is turned into text, its caption text stays.
- A profile without abbreviations removes their definitions from round-trip output as well.
- `LinkPolicy` finds the host a browser would open. `/\example.com`, `https:example.com` and `ftp://example.com` are external.
- With `LinkPolicy::internalOnly()` or an allowlist of domains, a URL without a host, such as `sms:123`, needs its scheme in `setAllowedSchemes()`. `mailto:` and `tel:` still pass.
- `setAllowInternal(false)` also covers relative URLs that start with a name, such as `page.html`.
- `ExternalLinksExtension` keeps other `rel` values of a link. `nofollow ugc` from the comment profile is no longer lost.

Markdown output:

- Text that Markdown would read as a tag, autolink, link or footnote is escaped in more places. If a paragraph holds a tag as text or code, or a link as code, a space separates it from a bare URL directly before it.
- A line break inside inline code becomes a space where the next line would start a block.

`HtmlToDjot`:

- Text in line blocks is escaped.
- Without `trustedRoundTrip: true`, round-trip attributes are used only if Djot syntax can hold their value as plain text. Other characters in a footnote label become `-`, with a number if that label is taken.
- An unknown `data-marker` gives the default list marker.

### Subclasses

- The protected method `SemanticSpanExtension::renderAttributes()` is gone. Extensions that write attributes can use `FilteredAttributesTrait`.
- `Table::getNestedNodes()` returns the caption too. Code that walks a document through `getChildren()` still does not see captions.

## Upgrading to 0.1.38

### Behavior changes: output now matches djot.js

These inputs render differently from 0.1.37:

- A tab after a list, heading or definition marker counts as the separating space. `-<TAB>item` is a list item, not a paragraph.
- A task box needs exactly one space after the list marker. `-  [x] a` (two spaces) is a plain item with the text `[x] a`.
- An escaped character in a heading counts for the generated id: `# a\*b c` gets `a-b-c` instead of `ab-c`. Update links to such ids.
- A block attribute that spans lines continues only on lines indented past its `{`. `{.a` followed by an unindented `.b}` is paragraph text.

### Subclasses of the parsers and `HtmlToDjot`

These methods have new optional parameters. PHP stops with a fatal error if a subclass overrides one of them with the old signature, so add the parameters there:

- `InlineParser::parse()`: `?array $segmentBreaks = null`
- `BlockParser::tryParseBlockAttributes()`: `?array $rawLines = null, ?array $lineMap = null`
- `BlockParser::tryParseParagraph()`: `int $takeLines = 1, ?string $braceLine = null`
- `AttributeParser::isValid()`: `bool $anyShorthandName = false`
- `HtmlToDjot::flushListItemInlineBuffer()`: `?bool &$firstIsInline = null` (by reference)

The protected method `HtmlToDjot::quoteLinkTitle()` is gone.

## Upgrading to 0.1.29

### Behavior change: tabs in code are preserved by default

Tabs in code blocks and inline code are now **preserved literally** instead of being converted to 4 spaces. This is spec-conformant (djot keeps tabs).

If you relied on the previous 4-space conversion, restore it explicitly:

```php
// Per renderer
$converter->getHtmlRenderer()->setCodeBlockTabWidth(4);

// Or via the opt-in extension
use Djot\Extension\TabNormalizationExtension;
$converter->addExtension(new TabNormalizationExtension()); // 4 spaces (configurable)
```

Note: a literal tab in `<pre>` renders at the browser's default tab width (usually 8), so enabling one of the above is recommended if you want a fixed width.

## Upgrading to 0.1.23

### Breaking Change: `significantNewlines` No Longer Sets `SoftBreakMode::Break`

Previously, enabling `significantNewlines` (either via constructor or `DjotConverter::withSignificantNewlines()`) would automatically set the soft break mode to `SoftBreakMode::Break`, rendering soft breaks as `<br>` tags.

These two features are now independent:

- **`significantNewlines`** (parser option): Controls whether block elements can interrupt paragraphs without blank lines (markdown-like behavior)
- **`SoftBreakMode`** (renderer option): Controls how soft breaks are rendered (`\n`, space, or `<br>`)

#### Migration

If your code relies on `withSignificantNewlines()` rendering soft breaks as `<br>`, you need to explicitly set the soft break mode:

**Before:**
```php
// This used to render soft breaks as <br>
$converter = DjotConverter::withSignificantNewlines();
```

**After:**
```php
use Djot\DjotConverter;
use Djot\Renderer\SoftBreakMode;

// Explicitly request <br> for soft breaks
$converter = DjotConverter::withSignificantNewlines(
    softBreakMode: SoftBreakMode::Break,
);

// Or using the constructor:
$converter = new DjotConverter(
    significantNewlines: true,
    softBreakMode: SoftBreakMode::Break,
);
```

#### Rationale

The two features serve different purposes:

1. **Significant newlines mode** is for markdown compatibility - allowing lists, blockquotes, and headings to interrupt paragraphs without requiring blank lines.

2. **Soft break mode** is for controlling line break visibility - useful for poetry, chat messages, or anywhere users expect pressing Enter to create a visible line break.

Bundling them together was confusing because:
- The factory method name `withSignificantNewlines()` didn't suggest it also changed soft break rendering
- Users wanting markdown-style block interruption didn't necessarily want visible soft breaks (or vice versa)
