# Handoff: djot-php output lane 2 (differential harness)

## Branches
- `wip/output2-harness` (this branch): harness only, tests + dev script. Codex rounds 1-3 fixed; round 4 was started and aborted (no verdict). Generators: `tests/Differential/*CaseGenerator.php`.
- `wip/output2-markdown-renderer`: fixes #390, #391, #397 plus footnote continuation indent, title attribute, code span padding, adjacent code spans. MD baseline 705 -> 130. Unit tests in `tests/TestCase/Renderer/MarkdownRendererTest.php` fail on master. Codex round 1 aborted before a verdict.
- HtmlToDjot (#384, #385, #393, #398, #399): not started in code. Planned edit for #399 below.

## GFM reader
pandoc 3.14, `pandoc -f gfm -t html --wrap=none`, binary from `DJOT_GFM_READER` or `pandoc` on PATH (`/home/marknb/.local/bin/pandoc` on the laptop). Run 8 in parallel via proc_open (`tests/Differential/GfmReader.php`).

## Baselines
- `tests/Fixture/Differential/markdown-gfm-corpus.jsonl`: line 1 `{"id":"_reader","reader":"pandoc 3.14"}`, then per case `djot`, `markdown` (renderer output), `gfm` (canonical reader HTML via `HtmlCanonicalizer`).
- `markdown-gfm-baseline.jsonl` / `html-roundtrip-baseline.jsonl`: ids of failing cases (html one also stores the Djot, so a changed known failure shows in the diff).
- Tests (`tests/TestCase/Differential/`): corpus equals generator; corpus Markdown equals current renderer output; failing set equals baseline exactly (new failure fails, fixed case must be removed); reader test runs only when the pandoc version matches the corpus.
- Regenerate: `php tests/Differential/update-fixtures.php markdown|html`. It refuses new failures unless `--accept-new`.
- CI cannot detect a PR that adds ids to the baseline file itself; review the baseline diff.

## Known noise / issues to file
- MD: 124 of the 130 remaining failures are ragged djot tables (`|` inside a link or `{+ +}` splits the cell in djot-php and djot.js alike); GFM cannot carry them.
- MD bugs found, not fixed: adjacent emphasis merges (`_x__y_` -> `*x**y*`), `[+]{.c}` at line start becomes a list item, consecutive ordered lists with the same delimiter merge (`3) a` then `x)` -> `10)`), undefined reference link writes `[x]()`.
- HtmlToDjot bugs seen in the baseline: attributes followed by a blank line before lists/tables/dl get lost (`{#a}\n\n- x`), list items starting with `+`, `- x`, `1. x`, `x)`, `::: x`, `| x |` not escaped, `[A]{abbr=..}` in an item read as a task list, hard break in a list item makes it loose, straight `"` not escaped (becomes curly), `<dt><code>``</code>` lost.

## Planned #399 edit (HtmlToDjot)
Add `isShorthandName()` (`/^[A-Za-z0-9_:-]+$/`, same grammar as `AttributeParser::isValid`) and `identityAttributeParts(id, classes)`: unsafe id -> `id="..."`, any unsafe class -> one `class="..."`. Use it at every `'#' .` / `'.' .` site (sections, processDiv, admonitions, collapsible, line block, getElementAttributes). `quoteAttributeValue` must stop accepting `.` unquoted. In processDiv only use the first class as fence class when it is shorthand-safe.

## Destination escaping for #384 (probed in djot-php and djot.js)
`\)`, `\(`, `\\`, `` \` `` all work in both. An unescaped backtick in a destination opens a code span in djot.js (not in djot-php), so escape it. Unbalanced `(`/`)` must be escaped. #398: write titles as `{title="..."}`.
