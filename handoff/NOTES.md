# Handoff #396 (one space before a task box)

Done: ListParser task regex `[-*+] \[` (one space), guard `$line[2] === '['`.
Differential (handoff/gen396.py): 3000 cases, master 1600 / branch 2664 match djot.js,
regressions 0. Not yet: failing-first test, fixture sample, Markdown import.

Left: MarkdownToDjot must normalize `-  [x]` to `- [x]` so imported Markdown tasks stay
tasks, also behind `> ` prefixes, but never inside fences (incl. indented fences, which
master's fence tracking misses since it only matches column 0). Check with a generated
Markdown set: render(md2djot(md)) on branch must equal master's for every case.
Do not touch HtmlToDjot. PR #413 only touches BlockParser.
