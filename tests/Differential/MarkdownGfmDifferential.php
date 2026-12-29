<?php

declare(strict_types=1);

namespace Djot\Test\Differential;

use Djot\DjotConverter;

/**
 * Djot -> HTML must match Djot -> Markdown -> HTML through a GFM reader, on the
 * content both formats carry (see HtmlCanonicalizer).
 *
 * The corpus stores each generated case with its Markdown and the canonical
 * reader output, so the comparison runs without a reader. Its first line names
 * the reader that produced it.
 */
class MarkdownGfmDifferential
{
    /**
     * @var int
     */
    public const SEED = 390;

    /**
     * @var int
     */
    public const COUNT = 2000;

    /**
     * @var string
     */
    public const CORPUS = 'markdown-gfm-corpus.jsonl';

    /**
     * @var string
     */
    public const BASELINE = 'markdown-gfm-baseline.jsonl';

    /**
     * @var string
     */
    public const READER_ID = '_reader';

    /**
     * @return array<string, string>
     */
    public static function cases(): array
    {
        return (new DjotCaseGenerator(self::SEED))->generate(self::COUNT);
    }

    public static function markdown(string $djot): string
    {
        return DjotConverter::markdown()->convert($djot);
    }

    public static function expected(string $djot): string
    {
        return (new HtmlCanonicalizer())->canonicalize((new DjotConverter())->convert($djot));
    }

    /**
     * @param array<string, array<string, string>> $corpus
     *
     * @return array<string, array{djot: string, markdown: string, expected: string, actual: string}>
     */
    public static function failures(array $corpus): array
    {
        $failures = [];
        foreach ($corpus as $id => $row) {
            if ($id === self::READER_ID) {
                continue;
            }
            $expected = self::expected($row['djot']);
            if ($expected !== $row['gfm']) {
                $failures[$id] = [
                    'djot' => $row['djot'],
                    'markdown' => $row['markdown'],
                    'expected' => $expected,
                    'actual' => $row['gfm'],
                ];
            }
        }

        return $failures;
    }
}
