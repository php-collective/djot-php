# Upgrade Guide

## Upgrading to 0.1.39

### Breaking change: a tab in indentation counts as one column

A tab counted as two columns before. It now counts as one, as in djot.js.

Documents indented with one tab per level keep their structure. These can change:

- Lists that mix tabs and spaces. In the list below, `b` was a sibling of `a` and is now nested in it:

  ```djot
  - c

  	- a

    - b
  ```

- Lines that start with a tab and a block marker. A tab-indented heading, block quote, table row, definition or attribute line was often read as text, and now opens its block.

To keep the old structure, replace each tab in the indentation of lists with two spaces before you upgrade.

Nothing changes in how lists nest if you use `nestedListsWithoutBlankLine`, `blocksInterruptParagraphs`, `nestedBlocksInLists` or `significantNewlines`: there a tab still counts as two columns.

`IndentationHelper::TAB_WIDTH` is now `1`. `getLeadingSpaces()` and `stripLeadingIndent()` take the tab width as an optional last parameter.

### Behavior changes: output now matches djot.js

- A caption runs to the next blank line, so a table right below one needs a blank line first. Before, a `|` line ended the caption.
- Attributes on the line above a caption are printed on its `<caption>` or `<figcaption>`. Before, they were dropped.
- Attributes above a footnote definition belong to the footnote. Before, they landed on the block after it.
- Image alt text keeps `--`, `---` and `...` as written, keeps line breaks, and includes math and raw inline content.
- `{0=x}`, `{#é}`, `{:a=b}`, `{_a=b}` and `{-a=b}` are attributes. Before, such a line was text.
- A block attribute that spans lines ends the heading, quote or list item above it, also when its first line is only `{` or has an open quoted value. In `# h`, `{title="a`, ` b"}`, `text`, the last line is now its own paragraph and no longer part of the heading.

`MarkdownToDjot` follows Markdown for numbered lines: `2. item` directly below paragraph text stays text, because only a list that starts with 1 can interrupt a paragraph. Add a blank line above the list to keep it a list.

### Behavior changes: importers

`MarkdownToDjot` follows CommonMark and GFM for blocks and emphasis:

- Tables get their header row when the separator has spaces (`| --- | --- |`), when the outer pipes are missing, and right below a paragraph. A cell or row that is not a table in GFM stays text.
- Indented code in list items, quotes and footnotes becomes a fenced block. Before, its content was converted as text.
- A row with fewer cells than the header gets the missing ones. Extra cells are kept, although GFM drops them.
- Emphasis can span lines and hold links, but does not cross the edge of a link text. `*` also works inside words (`2*3*4`), `_` does not. What stays text is escaped where Djot would read it as markup.
- A NUL character becomes U+FFFD.
- Only the first word of a fence's info string and a `[label]` are kept: ` ```php app/User.php ` becomes ` ```php `.
- Closing `#` signs of a heading are removed, `___` is a thematic break, and `>text` is a quote.
- A blank line now stands above a table, fence or break that follows text in a list item, so that list becomes loose.

`HtmlToDjot` keeps text directly inside `<ul>` and `<ol>`, splits a link around blocks into one link per block, and writes the attributes of figures, rules and nested lists. Text in a table outside its cells goes above the table, as in browsers. A `<div>` around `<dt>` and `<dd>` no longer hides them. Of a tag with more than 1000 attributes, only the first 1000 are read. The charset of a `<meta>` is read the same way with every libxml version, and ignored if the text is valid UTF-8. Other charsets than ISO-8859-1 need `ext-iconv`. A link that holds only a code block is written below the block, with its URL as the text. `<span class="math inline">\(...\)</span>` and `<span class="math display">\[...\]</span>`, as Djot renders math, become math again, and `<math>` no longer leaves a `$` behind the formula.

`BbcodeToDjot` leaves `[code]` content and addresses untouched, nests lists and quotes up to 100 levels, and escapes `*`, `_` and backticks in text. The first row of a table is now its header row, and text outside the cells goes above the table.

### Behavior changes: renderers

- `MarkdownRenderer` prints a table caption as a paragraph below the table.
- `PlainTextRenderer` prints `[x]` and `[ ]` for task items.
- `AnsiRenderer` keeps the indentation of code on the first line of the output.

### Behavior changes: filters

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

### Subclasses of `BlockParser`

These protected methods used to get an indented block with its indentation already removed from `$lines`. They now get the lines as written:

- `tryParseTable()`
- `tryParseList()` and `tryParseDjotDefinitionList()`, for definition lists
- `tryParseFootnoteDefinition()`
- `tryParseCaption()`
- `tryParseBlockAttributes()`

If you override one of them and look at the line, trim it first: `ltrim($lines[$start], " \t")`. Pass `$lines` to the parent method unchanged.

### Subclasses of the converters

Add the new optional parameter if you override `HtmlToDjot::formatCaptionText()`: `?DOMElement $caption = null`. PHP stops with a fatal error otherwise.

These protected methods are gone:

- `MarkdownToDjot`: `countDefinitions()`, `isDefinedOnce()` and `indentedCode()`
- `BbcodeToDjot`: `convertLists()`, `convertQuotes()` and `parseQuotesWithDepth()`, replaced by `convertContainers()`

### Subclasses of extensions, and table captions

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
