<?php

declare(strict_types=1);

namespace Djot\Test\Differential;

use RuntimeException;

/**
 * JSON Lines files under tests/Fixture/Differential: one object per line, keyed by `id`.
 */
class Fixtures
{
    public const DIRECTORY = __DIR__ . '/../Fixture/Differential';

    /**
     * @throws \RuntimeException
     *
     * @return array<string, array<string, string>>
     */
    public static function read(string $name): array
    {
        $path = self::DIRECTORY . '/' . $name;
        if (!is_file($path)) {
            return [];
        }
        $rows = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($row) || !isset($row['id'])) {
                throw new RuntimeException('Malformed line in ' . $name . ': ' . $line);
            }
            $rows[(string)$row['id']] = array_map('strval', $row);
        }

        return $rows;
    }

    /**
     * @param string $name
     * @param array<string, array<string, string>> $rows
     *
     * @throws \RuntimeException
     */
    public static function write(string $name, array $rows): void
    {
        if (!is_dir(self::DIRECTORY)) {
            mkdir(self::DIRECTORY, 0777, true);
        }
        $lines = '';
        foreach ($rows as $id => $row) {
            $lines .= json_encode(['id' => (string)$id] + $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        }
        if (file_put_contents(self::DIRECTORY . '/' . $name, $lines) !== strlen($lines)) {
            throw new RuntimeException('Cannot write ' . $name);
        }
    }
}
