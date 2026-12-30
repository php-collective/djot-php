<?php

declare(strict_types=1);

namespace Djot\Extension;

/**
 * Optional extension lifecycle hook for clearing per-document state before parse().
 *
 * Runs for every document, so nothing leaks from the one before, also when that one ended in an exception.
 */
interface BeforeParseExtensionInterface extends ExtensionInterface
{
    public function beforeParse(): void;
}
