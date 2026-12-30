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
- `{0=x}`, `{#é}`, `{:a=b}`, `{_a=b}` and `{-a=b}` are attributes. Before, such a line was text. `{-a=b-}` and `{_a=b_}` on a line of their own stay a deletion and emphasis, which differs from djot.js. Directly below a heading, quote or list item, such a line now continues it like any other text.
- `{-a=b-}` and `{_a=b_}` right after a span, link, code or other inline element, after a list marker, or as the last line of a list item are a deletion and emphasis too. Before, they became attributes and the text was lost.
- A list that starts with a letter that is also a Roman numeral (`d.`, `i.`) and goes on with the next letter is one alphabetic list, also when an item has several lines or the list is indented. Before, it was split into a Roman and an alphabetic list.
- A highlight can hold raw inline content: ``{=a `b`{=html} c=}`` is one highlight. Before, it was text.
- A block attribute that spans lines ends the heading, quote or list item above it, also when its first line is only `{` or has an open quoted value. In `# h`, `{title="a`, ` b"}`, `text`, the last line is now its own paragraph and no longer part of the heading.
- Braces after a table row that are no attributes are text, and the line is a paragraph: `|a|{-gone-}`. Before, the braces and their content were lost.
- An `id` inside a table caption is reserved: a heading that would get the same id takes the next free one.
- An invalid UTF-8 byte is written as U+FFFD in HTML. Before, the whole text, code, URL or attribute value was empty.
- References to one definition stop after 10 MB of copied URLs and attributes, or 16 times the source if that is more. Further ones have no `href`.
- A custom inline pattern with alternatives, such as `/foo|bar/`, matches only at the current position. Before, a later match could repeat or drop text.

### Behavior changes: parser options

- With `blocksInterruptParagraphs`, `nestedBlocksInLists` or `significantNewlines`, a list item that starts with a quote, table, heading or list keeps the next lines of that block together: `- > a`, `  > b` is one quote. Before, every line became a quote or table of its own.
- With `blocksInterruptParagraphs` or `significantNewlines`, a `~~~` line interrupts a paragraph and starts a code block, as a line of three backticks does. A line like `~~~not a fence` starts none and no longer interrupts, with backticks too.

### Behavior changes: extensions

- `TabsExtension` and `CodeGroupExtension` keep content beside the tabs or code blocks: above the first one it comes before the labels, otherwise below the panels. Before, it was lost. If you use the CSS from the docs, add the new rules for this content.
- `TabsExtension` keeps code, math, symbols and image alt text of a heading in the tab label. The round trip keeps the markup of the label, and tabs with divs inside.
- In round-trip mode, `CodeGroupExtension` still stores the original lines of the group, except in safe mode, when a profile changed the document, after `transform()`, and when the group uses a reference, footnote or abbreviation defined outside it. Then it writes the source from the document, as `TabsExtension` always does: references become inline links, and comments and unused definitions are gone. A tab label keeps code, emphasis, strong and plain links; the rest becomes text.
- Round-trip mode no longer changes footnote numbers or ids on a page with tabs.
- `data-wikilink`, `data-citation-id` and `data-citation-keys` keep text such as `Data: Types`. Before, it was taken for a dangerous URL and removed.
- `AutolinkExtension`, `WikilinksExtension` and `HeadingReferenceExtension` create no link inside the text of a link. Before, the output had an `<a>` in an `<a>`.
- Table captions take part in everything that walks the document: heading references, citation and mention resolvers, `InlineFootnotesToParenthesesTransform`, and profiles.
- A table is the parent of its caption (`getParent()`).
- `CitationsExtension` numbers the citations of every document from 1. Before, a second `convert()` went on with the next number.
- `HeadingReferenceExtension` finds headings with quotes of the locale set by `SmartQuotesExtension`, and keeps `$10` in an unresolved reference. In round-trip mode the link always has `data-djot-heading-ref-display`, so quotes and `*` in a reference survive. A reference whose label a profile removed prints nothing.
- Rendering one parsed document twice gives the same output with `HeadingReferenceExtension`, `SemanticSpanExtension`, `FigureGroupExtension` and `HeadingPermalinksExtension`. Permalinks are no longer part of the document after `render()`. Attributes that a listener or `DefaultAttributesExtension` sets on nodes stay in the document, so the round-trip source of a second render can contain them.
- `MentionsExtension` leaves the `@example` in `me@example.org` as text.

### Behavior changes: converters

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

- Text that Markdown would read as a tag, autolink, link or footnote is escaped in more places. A space separates a bare URL from an escaped tag, code or a link directly after it, if the paragraph holds a tag as text or code, or a link as code.
- A placeholder directly after a bare scheme or `www.` is written with an entity: `https://&lt;host>/docs`.
- A line of a paragraph that prints nothing, such as one with only a comment, no longer leaves a blank line. The blank line split the paragraph.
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

The public method `ListParser::disambiguateListStyle()` is gone. `BlockParser` settles the style of a list while it reads the items.

### Subclasses of the extensions and nodes

- `CodeGroupExtension::reconstructDjotSource()` takes the active `HtmlRenderer` as third parameter.
- `HeadingReferenceExtension` keeps only `normalizeQuotes()`, `$cssClass`, `$headingTargets` and `$headingTargetCounts` of its protected members. The parsed link has no `data-heading-ref` attribute any more, and its URL is `#` in the document.
- `TabsExtension::renderDefinitionListToDjot()`, `renderTableToDjot()` and `renderAlignedSeparator()` are gone. `HtmlToDjot` writes these blocks.
- `Link::setReferenceLabel()` and `Image::setReferenceLabel()` accept `null`. Change the parameter to `?string` if you override them.
- The protected method `SemanticSpanExtension::renderAttributes()` is gone. Extensions that write attributes can use `FilteredAttributesTrait`.
- `Node::getNestedNodes()` returns the children, and for a table its caption too. Code that walks a document through `getChildren()` still does not see captions.

### Subclasses of the converters

Add the new optional parameter if you override `HtmlToDjot::formatCaptionText()`: `?DOMElement $caption = null`. PHP stops with a fatal error otherwise.

These protected methods are gone:

- `MarkdownToDjot`: `countDefinitions()`, `isDefinedOnce()` and `indentedCode()`
- `BbcodeToDjot`: `convertLists()`, `convertQuotes()` and `parseQuotesWithDepth()`, replaced by `convertContainers()`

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
