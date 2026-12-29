<?php

declare(strict_types=1);

namespace Djot\Test\Differential;

use RuntimeException;

/**
 * Runs pandoc's GFM reader (`pandoc -f gfm -t html`) over many inputs in parallel.
 *
 * The binary comes from DJOT_GFM_READER or PATH. Without one, the differential
 * test checks the committed corpus only.
 */
class GfmReader
{
    private function __construct(private string $binary, private string $version)
    {
    }

    public static function locate(): ?self
    {
        if (!function_exists('exec') || !function_exists('proc_open')) {
            return null;
        }
        $candidates = array_filter([getenv('DJOT_GFM_READER') ?: null, 'pandoc']);
        foreach ($candidates as $candidate) {
            $output = [];
            $status = 1;
            exec(escapeshellarg($candidate) . ' --version 2>/dev/null', $output, $status);
            if ($status === 0 && isset($output[0]) && str_starts_with($output[0], 'pandoc ')) {
                return new self($candidate, trim($output[0]));
            }
        }

        return null;
    }

    public function version(): string
    {
        return $this->version;
    }

    /**
     * @param array<string, string> $inputs Key => Markdown
     * @param int $parallel
     *
     * @throws \RuntimeException
     *
     * @return array<string, string> Key => HTML
     */
    public function readAll(array $inputs, int $parallel = 8): array
    {
        $command = escapeshellarg($this->binary) . ' -f gfm -t html --wrap=none';
        $queue = $inputs;
        $running = [];
        $results = [];
        $active = 0;
        while ($queue || $running) {
            while ($queue && $active < $parallel) {
                $key = (string)array_key_first($queue);
                $input = $queue[$key];
                unset($queue[$key]);
                $pipes = [];
                $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
                if (!is_resource($process)) {
                    throw new RuntimeException('Cannot start ' . $command);
                }
                fwrite($pipes[0], $input);
                fclose($pipes[0]);
                $running[$key] = [$process, $pipes];
                $active++;
            }
            $key = (string)array_key_first($running);
            [$process, $pipes] = $running[$key];
            unset($running[$key]);
            $active--;
            $results[$key] = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0) {
                throw new RuntimeException('GFM reader failed on case ' . $key);
            }
        }

        return $results;
    }
}
