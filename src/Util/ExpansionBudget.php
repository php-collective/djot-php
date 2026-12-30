<?php

declare(strict_types=1);

namespace Djot\Util;

/**
 * Limits the bytes that repeated references to one definition may add to a document.
 *
 * Many references to one long URL would otherwise grow the output with the square of the input.
 *
 * @internal
 */
final class ExpansionBudget
{
    /**
     * @var int
     */
    private const BASE = 10_000_000;

    /**
     * @var int
     */
    private const FACTOR = 16;

    private int $left;

    public function __construct(int $sourceLength)
    {
        $this->left = max(self::BASE, self::FACTOR * $sourceLength);
    }

    /**
     * Whether $bytes still fit; they count only if they do.
     */
    public function charge(int $bytes): bool
    {
        if ($bytes > $this->left) {
            return false;
        }
        $this->left -= $bytes;

        return true;
    }
}
