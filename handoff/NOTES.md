# Handoff #388 (quotes after a colon)

Approach: quotes after `:` (and an adjacent run of quotes starting there) follow djot.js
betweenMatched: close the innermost live opener unless it ends right before, else open if
djot.js can open, else default glyph off the stack. Openers djot.js never stacks (next is
space/end, single after a char outside its opentest set) or drops (a pair closed over them)
are marked stale in `staleQuoteOpeners`.

Differential (handoff/gen388.py, seeds 388 and 7): 3000 cases master 1996 / branch 2774,
regressions 0; 4000 cases master 2739 / branch 3715, regressions 0. Fixture: 400 cases in
tests/Fixture/Parser/smart-quotes-after-colon.json (fails 300 on master).

Open codex round 1 findings (not fixed yet):
- P1 quadratic: staleEnclosedQuoteOpeners walks both stacks on every close
  (`str_repeat('" ', n) . str_repeat('b" ', n)`); walk from newest, stop at order <= closed.
- P1 quadratic: colon lookup rescans stale openers (`str_repeat('" ', n) . str_repeat('x:" ', n)`);
  keep a live-opener stack / cached index.
- P2 `[word 'note](url):'` gives `‘note</a>:’`, djot.js and master `’note`: mark single
  openers inside completed links/emphasis/spans stale on nested parse return. Add this shape
  (quotes inside links/spans followed by `:'`) to the generator.
- P2 lastQuoteNode retains the AST after parse: clear it at end of parse() or keep identity only.
- P2 NBSP: `key:"\u00A0value"` must use djot.js whitespace (space, tab, CR, LF) for the new
  open/stale decisions, not `$space` (which includes U+00A0). Add NBSP to the generator.
