A line at the left margin after a container body only continues that body as lazy paragraph text, and only while the deepest open block takes inline text (djot.js `isLazy`). List items and definition bodies used to decide this with a line tracker that does not know where nested list items, fences and quotes really end. They now ask the block parser: a structure-only re-parse of the body (no inline parsing, no warnings, references or attributes leak out) records which lines a paragraph, heading or caption took as continuation lines. Answers are cached across nesting levels, a lazy run is probed only at its first line, and probes re-run only once the body has doubled, so the extra work stays linear. An overall budget caps it for hostile input.

When the probe cannot answer, the old tracker decides as before:

- a parser with custom block patterns registered (for example `LineBlockDivExtension`), since the probe cannot run their callbacks
- a document that spends the probe budget

## #373: thematic break after a nested list in a list item

```
- x

  - a
  ---
outside
```

Before:

```html
<ul>
<li>
x
<ul>
<li>
a
</li>
</ul>
<hr>
outside
</li>
</ul>
```

After (same as djot.js):

```html
<ul>
<li>
x
<ul>
<li>
a
</li>
</ul>
<hr>
</li>
</ul>
<p>outside</p>
```

## #401: fence in a closed list item inside a definition

```
: t

  - first

    ~~~
    body
  - next
lazy
```

Before:

```html
<dl>
<dt>t</dt>
<dd>
<ul>
<li>
<p>first</p>
<pre><code>body
</code></pre>
</li>
<li>
<p>next</p>
</li>
</ul>
</dd>
</dl>
<p>lazy</p>
```

After (same as djot.js):

```html
<dl>
<dt>t</dt>
<dd>
<ul>
<li>
<p>first</p>
<pre><code>body
</code></pre>
</li>
<li>
<p>next
lazy</p>
</li>
</ul>
</dd>
</dl>
```

## #401: fence line inside a reference URL

```
: t

  [r]: url
    ~~~
  [r][]
lazy
```

Before:

```html
<dl>
<dt>t</dt>
<dd>
<p><a href="url~~~">r</a></p>
</dd>
</dl>
<p>lazy</p>
```

After (same as djot.js):

```html
<dl>
<dt>t</dt>
<dd>
<p><a href="url~~~">r</a>
lazy</p>
</dd>
</dl>
```

The tab case from #401 (`  \t| x |` after `  ---`) is now consistent inside djot-php: the line is a paragraph and the lazy line continues it. djot.js still reads that line as a table because it counts a tab in the indent differently; that width difference is a separate issue.

## Lazy line after a nested definition body

```
: t

  : u

    - a
    ---
  outside
after
```

Before:

```html
<dl>
<dt>t</dt>
<dd>
<dl>
<dt>u</dt>
<dd>
<ul>
<li>
a
</li>
</ul>
<hr>
<p>outside
after</p>
</dd>
</dl>
</dd>
</dl>
```

After (same as djot.js):

```html
<dl>
<dt>t</dt>
<dd>
<dl>
<dt>u</dt>
<dd>
<ul>
<li>
a
</li>
</ul>
<hr>
</dd>
</dl>
<p>outside
after</p>
</dd>
</dl>
```

## Smaller fixes in the same code

- A thematic break that mixes `-` and `*` (`-*-`) now ends a definition body paragraph, as in djot.js: `: t\n\n  x\n-*-\nend` gave `<p>x\n-*-\nend</p>` inside the `<dd>`.
- A continuation description (`: +`) no longer inherits the indent bookkeeping of the description before it.

## djot.js differential

8000 generated list, definition and quote inputs, each rendered by djot.js (fresh process per case), master and this branch:

| set | cases | master differs from djot.js | branch differs | regressions | fixes |
|-----|------:|------:|------:|------:|------:|
| 1 | 2500 | 670 | 665 | 0 | 5 |
| 2 | 3000 | 957 | 947 | 0 | 10 |
| 3 | 2500 | 833 | 818 | 0 | 15 |

## Timing on hostile inputs (seconds)

| input | master | branch |
|-------|------:|------:|
| 1000 sibling items 20 levels deep, then a lazy line | 0.564 | 0.975 |
| 100 nested definitions, a lazy line per level (21 KB) | 0.532 | 0.990 |
| 100 nested list items, a lazy line per level (21 KB) | 0.415 | 1.235 |
| 100 nested items, staggered lazy lines (21 KB) | 1.063 | 1.174 |
| `- x / - a / lazy` repeated 2000 times | 1.015 | 0.923 |
| definition with 2000 `- a / lazy` pairs | 0.251 | 0.607 |
| list item with 1500 `- a / lazy / more` triples | 0.242 | 0.532 |

Closes #373
Closes #401
