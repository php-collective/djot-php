# Converters

Converters transform other markup formats into Djot, useful for content migration.

## MarkdownToDjot

Converts Markdown syntax to Djot syntax. This is a source-to-source transformation that handles common Markdown patterns.

```php
use Djot\Converter\MarkdownToDjot;

$converter = new MarkdownToDjot();
$djot = $converter->convert($markdownText);
```

Raw HTML remains inert by default. Enable preservation only for trusted input:

```php
$converter = new MarkdownToDjot(trustedRawHtml: true);
```

In this mode, raw HTML is retained through Djot raw-inline syntax and may be emitted by the HTML renderer.

**Conversion Table:**

| Markdown | Djot Output |
|----------|-------------|
| `**bold**` | `*bold*` |
| `__bold__` | `*bold*` |
| `*italic*` | `_italic_` |
| `***bold italic***` | `*_bold italic_*` |
| `~~strikethrough~~` | `{-strikethrough-}` |
| `==highlight==` | `{=highlight=}` |
| `^superscript^` | `{^superscript^}` |
| `~subscript~` | `{~subscript~}` |

**File Operations:**

```php
// Convert file and get result
$djot = $converter->convertFile('/path/to/file.md');

// Convert file and save (replaces .md with .djot)
$converter->convertFileAndSave('/path/to/file.md');

// Convert file and save to specific path
$converter->convertFileAndSave('/path/to/input.md', '/path/to/output.djot');
```

**Behavior:**
- Preserves code blocks and inline code (no conversion inside them)
- Preserves character-reference meaning and Markdown reference links
- Handles nested formatting (bold inside italic, etc.)
- Safe to run on mixed Markdown/Djot content
- Finds blocks and emphasis by the CommonMark and GFM rules, and adds the blank lines Djot needs between blocks
- Setext headings (text underlined with `===` or `---`) become `#` and `##` headings, and indented code becomes a fenced block
- Tables get outer pipes, a separator without spaces, and the missing cells of short rows; cells beyond the header are kept
- Keeps the language and a `[label]` of a code fence; other words after the language are dropped
- A block that follows text in a list item gets a blank line above it, which makes the list loose

**Use Cases:**
- Migrating Markdown documentation to Djot
- Converting existing content libraries
- Batch processing Markdown files

## BbcodeToDjot

Converts BBCode markup to Djot. Useful for migrating forum content.

```php
use Djot\Converter\BbcodeToDjot;

$converter = new BbcodeToDjot();
$djot = $converter->convert($bbcodeText);
```

**Conversion Table:**

| BBCode | Djot Output |
|--------|-------------|
| `[b]bold[/b]` | `*bold*` |
| `[i]italic[/i]` | `_italic_` |
| `[u]underline[/u]` | `{+underline+}` |
| `[s]strike[/s]` | `{-strike-}` |
| `[sup]super[/sup]` | `^super^` |
| `[sub]sub[/sub]` | `~sub~` |
| `[url=http://...]text[/url]` | `[text](url)` |
| `[url]http://...[/url]` | `<url>` |
| `[img]url[/img]` | `![](url)` |
| `[code]...[/code]` | ` ```...``` ` |
| `[code=php]...[/code]` | ` ```php...``` ` |
| `[quote]...[/quote]` | `> ...` |
| `[quote=Author]...[/quote]` | `> ...` with `^ Author` below |
| `[list][*]...[/list]` | `- ...` |
| `[list=1][*]...[/list]` | `1. ...` |
| `[hr]` | `---` |
| `[spoiler]...[/spoiler]` | `::: spoiler` |
| `[spoiler=Title]...[/spoiler]` | `{title="Title"}\n::: spoiler` |
| `[table]...[/table]` | Djot table syntax |
| `[youtube]ID[/youtube]` | `![YouTube](url)` |

The content of `[code]` and addresses stay as they are. In other text, `*`, `_`, braces and backticks are escaped. Lists and quotes can be nested in each other.

**Stripped Tags:**
- `[size=X]` - no Djot equivalent
- `[color=X]` - no Djot equivalent
- `[font=X]` - no Djot equivalent
- `[center]`, `[left]`, `[right]` - alignment not supported

**Example:**

```php
$bbcode = <<<'BBCODE'
[b]Welcome![/b]

Check out [url=https://example.com]our site[/url].

[quote=Admin]Please read the rules.[/quote]

[list]
[*]Rule 1
[*]Rule 2
[/list]
BBCODE;

$djot = $converter->convert($bbcode);
```

Output:
```djot
*Welcome!*

Check out [our site](https://example.com).

> *Admin wrote:*
> Please read the rules.

- Rule 1
- Rule 2
```

**Use Cases:**
- Migrating forum content to modern platforms
- Converting archived discussions
- Importing user-generated content from legacy systems

## HtmlToDjot

Converts HTML to Djot markup. Useful for importing content from CMS systems, WYSIWYG editors, or web scraping.

```php
use Djot\Converter\HtmlToDjot;

$converter = new HtmlToDjot();
$djot = $converter->convert($html);
```

By default, text and attributes of the HTML never become raw HTML or attributes in the Djot. Round-trip attributes with values that Djot syntax cannot hold as plain text are read as ordinary HTML. For HTML that djot-php rendered from a document you trust, `new HtmlToDjot(trustedRoundTrip: true)` takes them as they are, including raw HTML and the source of code blocks, tabs and diagrams.

The converter is no sanitizer. Render the result with [safe mode](./safe-mode) if you do not trust the HTML.

**Conversion Table:**

| HTML | Djot Output |
|------|-------------|
| `<strong>`, `<b>` | `*bold*` |
| `<em>`, `<i>` | `_italic_` |
| `<u>`, `<ins>` | `{+underline+}` |
| `<s>`, `<del>`, `<strike>` | `{-deleted-}` |
| `<mark>` | `{=highlighted=}` |
| `<sup>` | `^superscript^` |
| `<sub>` | `~subscript~` |
| `<code>` | `` `code` `` |
| `<pre><code>` | ` ```code block``` ` |
| `<a href="...">` | `[text](url)` |
| `<img src="..." alt="...">` | `![alt](src)` |
| `<h1>` - `<h6>` | `#` - `######` |
| `<p>` | Paragraph |
| `<blockquote>` | `> quote` |
| `<ul>`, `<ol>` | `- item` / `1. item` |
| `<hr>` | `---` |
| `<br>` | `\` (hard break) |
| `<table>` | Djot table syntax |
| `<table>` + `<caption>` | Table with `^ caption` |
| `<dl>`, `<dt>`, `<dd>` | Definition list |
| `<span class="x">` | `[text]{.x}` |
| `<span class="math inline">\(x\)</span>`, `<math>` | `` $`x` `` |
| `<span class="math display">\[x\]</span>`, `<math display="block">` | `` $$`x` `` |
| `<figure>` + `<img>` + `<figcaption>` | Image with `^ caption` |
| `<figure>` + `<blockquote>` + `<figcaption>` | Block quote with `^ caption` |

Djot can only spell a leading header row, so a `<th>` elsewhere imports as a data cell.

**File Operations:**

```php
// Convert file and get result
$djot = $converter->convertFile('/path/to/file.html');
```

**Example:**

```php
$html = <<<'HTML'
<article>
  <h1>Welcome</h1>
  <p>This is <strong>important</strong> and <em>emphasized</em>.</p>
  <ul>
    <li>First item</li>
    <li>Second item</li>
  </ul>
  <blockquote>A famous quote</blockquote>
  <pre><code class="language-php">echo "Hello";</code></pre>
</article>
HTML;

$djot = $converter->convert($html);
```

Output:
```djot
# Welcome

This is *important* and _emphasized_.

- First item
- Second item

> A famous quote

```php
echo "Hello";
```
```

**Behavior:**
- Strips `<script>`, `<style>`, and `<noscript>` tags
- Normalizes whitespace (multiple spaces/newlines become single space)
- Escapes Djot-significant characters in text so literal content survives the
  next parse. Text such as `a *b* c`, a leading `- item`, or `[text](url)` that
  came from outside Djot (a WYSIWYG editor, CMS export, or pasted HTML) stays
  literal instead of being re-interpreted as emphasis, a list, or a link.
  Underscores are escaped everywhere, including intraword (`snake\_case`),
  because Djot emphasis works inside words. Verbatim contexts
  (`<pre>`/code) are never escaped.
- Preserves whitespace inside `<pre>` blocks
- Detects code language from `class="language-xxx"` attribute
- Converts `<span>` with class/id to Djot span syntax
- Handles nested lists
- Handles tables with headers
- Keeps content past deep nesting: libxml stops parsing at 256 levels, so
  elements nested deeper than 128 levels are flattened to their text instead of
  cutting off the rest of the document

### Round-Trip Mode

For lossless Djot→HTML→Djot round-trips of supported constructs, enable round-trip mode. This adds data attributes to preserve Djot-specific syntax that would otherwise be lost. Round-trips preserve semantics and Djot-specific syntax markers; purely cosmetic details (such as the exact fence length of a code block) are normalized.

```php
use Djot\DjotConverter;
use Djot\Converter\HtmlToDjot;

// Via constructor
$djotConverter = new DjotConverter(roundTripMode: true);

// Or via renderer
// $djotConverter = new DjotConverter();
// $djotConverter->getHtmlRenderer()->setRoundTripMode(true);

$djot = '***';  // Asterisk thematic break
$html = $djotConverter->convert($djot);
// Output: <hr data-char="*">

$htmlToDjot = new HtmlToDjot();
$back = $htmlToDjot->convert($html);
// Output: *** (preserved!)
```

**What round-trip mode preserves:**

| Element | Data Attribute | Purpose |
|---------|----------------|---------|
| Thematic breaks | `data-char` | Preserves `*` vs `-` character |
| Unordered lists | `data-marker` | Preserves `*`, `+`, or `-` marker |
| Ordered lists | `data-marker` | Preserves `)` vs `.` delimiter |
| Reference links | `data-djot-ref` | Preserves `[text][ref]` and `[text][]` syntax |
| Autolinks | `data-djot-autolink` | Preserves `<url>` and `<email>` syntax |
| Custom heading IDs | `data-djot-explicit-id` | Preserves `{#custom-id}` on headings |
| Heading references | `data-djot-heading-ref*` | Preserves `[[Heading]]` / `[[Heading|Text]]` syntax |
| Shifted headings | `data-djot-source-level` | Preserves original Djot heading level during HTML round-trips |
| Inline footnotes | `data-djot-inline-footnote-*` | Preserves inline-footnote syntax and custom footnote class |
| Table separator widths | `data-djot-col-widths` | Preserves original table separator widths during HTML round-trips |
| Code blocks | `data-djot-src` | Preserves language and content (fence length is normalized to the shortest safe length) |
| Mermaid diagrams | `data-djot-src` | Preserves full mermaid source |
| Code groups | `data-djot-src` | Preserves code group structure |
| Tabs | `data-djot-src` | Preserves tab structure |
| Footnotes | `data-djot-footnote-label` | Preserves `[^label]` and `[^label]: content` syntax |
| Admonitions | `data-djot-admonition-type` | Preserves `::: type` div syntax with AdmonitionExtension |
| Line blocks | class `line-block` | Preserves `\| Line` syntax via div.line-block detection |
| Raw inline | `data-djot-raw` | Preserves `` `content`{=format} `` syntax for any format |
| Escaped characters | `data-djot-escaped` | Wraps escaped punctuation in span to preserve `\*`, `\_`, etc. |
| Abbreviation definitions | `data-djot-abbreviations` | Stores definitions in template element for restoration |

Without round-trip mode, these elements use defaults when converting back:
- Thematic breaks → `---`
- Unordered lists → `-` marker
- Ordered lists → `.` delimiter
- Reference links → inline links `[text](url)`
- Autolinks → inline links `[url](url)`
- Custom heading IDs → auto-generated IDs (not preserved)
- Heading references → ordinary links such as `[Text](#heading-id)`
- Shifted headings → rendered heading level
- Inline footnotes → regular footnote HTML without inline-footnote provenance
- Tables → regenerated separator widths based on converted cell content
- Footnotes → still work but original labels may not be preserved
- Admonitions → rendered as generic div structure
- Line blocks → still detected via `div.line-block` class
- Raw inline → HTML format outputs directly without wrapper, non-HTML formats are stripped
- Escaped characters → literal characters (escapes consumed during parsing)
- Abbreviation definitions → expanded inline (definitions not preserved)

**Extensions with round-trip support:**

The following extensions support round-trip via the `data-djot-src` attribute:
- `CodeGroupExtension` - Code groups with tabs
- `TabsExtension` - Generic tabs containers
- `MermaidExtension` - Mermaid diagrams

The source of tabs is always written from the document, so it follows edits, transforms and filters. It holds nothing that safe mode or the profile removed, and nothing that listeners add during that render, such as permalinks. References become inline links. Comments, unused definitions and the exact text of raw HTML are not kept.

A code group stores its original lines, so an edit of its nodes does not show up there. Its source is written from the document, with the same limits as for tabs:

- in safe mode
- when the profile has a link policy or changed anything in the document
- when the group uses a reference, footnote or abbreviation that is undefined or defined outside the group
- when the group has a URL with a dangerous scheme such as `javascript:`
- after `DjotConverter::transform()`
- when the closing fence is missing

A tab label keeps code, emphasis, strong and links without special characters in the URL. Everything else in the label becomes plain text.

The following extensions support round-trip via specific data attributes:
- `HeadingReferenceExtension` - Wikilinks `[[Heading]]`
- `InlineFootnotesExtension` - Inline footnotes
- `MentionsExtension` - `@username` patterns (via `data-username`) and `#tag` patterns (via `data-tag`)
- `AdmonitionExtension` - Admonition divs with type/title/collapsible (via `data-djot-admonition-*`)

When using explicit AST transforms through `DjotConverter::transform()`, renderer-aware transforms such as `HeadingLevelShiftTransform` automatically preserve round-trip metadata when the converter uses `HtmlRenderer` with round-trip mode enabled.

### Round-Trip Limitations

Some Djot features cannot survive round-trip conversion due to semantic equivalence in HTML:

| Element | Behavior | Reason |
|---------|----------|--------|
| Smart quotes (`"..."`) | Converted to curly quotes | Parser feature, not loss of information |

These behaviors are correct and intentional - smart quotes enhance typography while preserving meaning.

### Section Wrapping

By default, Djot HTML wraps document-level headings in `<section>` elements and places the heading id on the section. Disable this HTML-only option when you need flat heading markup:

```php
use Djot\DjotConverter;

$converter = new DjotConverter(sections: false);
```

With section wrapping off, the heading keeps its id inline:

```html
<h2 id="setup">Setup</h2>
```

The default is on, and the footnote endnotes section is unaffected. In the CLI, use `--no-sections`.

**Use Cases:**
- Converting WYSIWYG editor output
- Migrating HTML documentation to Djot
