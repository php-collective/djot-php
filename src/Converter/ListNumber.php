<?php

declare(strict_types=1);

namespace Djot\Converter;

/**
 * Numbers of ordered lists in the styles of the HTML `type` attribute.
 *
 * @internal
 */
final class ListNumber
{
    /**
     * Whether Djot reads the numbers from $start on as $type: letters end at z, and a first letter
     * such as `i` would be a roman number.
     */
    public static function supports(string $type, int $start, int $count): bool
    {
        return match ($type) {
            'a', 'A' => $start > 0 && $start + $count - 1 <= 26 && !str_contains('ivxlcdm', strtolower(self::format($type, $start))),
            'i', 'I' => $start > 0 && $start + $count - 1 < 4000,
            default => false,
        };
    }

    public static function format(string $type, int $number): string
    {
        return match ($type) {
            'a' => substr('abcdefghijklmnopqrstuvwxyz', $number - 1, 1),
            'A' => substr('ABCDEFGHIJKLMNOPQRSTUVWXYZ', $number - 1, 1),
            'i' => strtolower(self::roman($number)),
            'I' => self::roman($number),
            default => (string)$number,
        };
    }

    private static function roman(int $number): string
    {
        $result = '';
        $values = ['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1];
        foreach ($values as $numeral => $value) {
            $result .= str_repeat($numeral, intdiv($number, $value));
            $number %= $value;
        }

        return $result;
    }
}
