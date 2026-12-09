<?php

namespace ClarionApp\ProjectPortfolio\Notes;

use ClarionApp\ProjectPortfolio\Scan\SecretPatterns;

/**
 * Reads `diff --numstat -z --no-renames` output as it streams. Each entry
 * is `added TAB removed TAB path NUL` (`-` `-` for a binary file); output
 * may arrive split anywhere.
 *
 * - The totals cover every entry read, secret-pattern ones included.
 * - Only the KEEP entries with the most changed lines are kept, largest
 *   first, ties by path bytes; a binary entry ranks as 0 lines (counts
 *   null) and is kept by name while there is room.
 * - A path matching the secret patterns is counted and never kept.
 * - Once MAX_ENTRIES entries were read and more output arrives, feed()
 *   gives false (the caller stops git) and the result says it was cut
 *   short; later output changes nothing.
 */
final class NumstatParser
{
    /** The most entries read. */
    public const MAX_ENTRIES = 50000;

    /** The most entries kept by name. */
    public const KEEP = 500;

    private string $buffer = '';

    /** @var list<array{path: string, added: ?int, removed: ?int, binary: bool}> */
    private array $kept = [];

    private int $totalFiles = 0;
    private int $totalAdded = 0;
    private int $totalRemoved = 0;
    private int $binaryCount = 0;
    private int $secretCount = 0;
    private bool $cutShort = false;

    /** Take the next piece of output; false once no more is wanted. */
    public function feed(string $chunk): bool
    {
        if ($this->cutShort) {
            return false;
        }
        if ($chunk === '') {
            return true;
        }

        $this->buffer .= $chunk;

        while (($end = strpos($this->buffer, "\0")) !== false) {
            if ($this->totalFiles >= self::MAX_ENTRIES) {
                break;
            }
            $record = substr($this->buffer, 0, $end);
            $this->buffer = (string) substr($this->buffer, $end + 1);
            $this->read($record);
        }

        if ($this->totalFiles >= self::MAX_ENTRIES && $this->buffer !== '') {
            $this->cutShort = true;
            $this->buffer = '';

            return false;
        }

        return true;
    }

    /**
     * @return array{entries: list<array{path: string, added: ?int, removed: ?int, binary: bool}>, total_files: int, total_added: int, total_removed: int, binary_count: int, secret_count: int, cut_short: bool}
     */
    public function result(): array
    {
        $this->trim();

        return [
            'entries'       => $this->kept,
            'total_files'   => $this->totalFiles,
            'total_added'   => $this->totalAdded,
            'total_removed' => $this->totalRemoved,
            'binary_count'  => $this->binaryCount,
            'secret_count'  => $this->secretCount,
            'cut_short'     => $this->cutShort,
        ];
    }

    private function read(string $record): void
    {
        $fields = explode("\t", $record, 3);
        if (count($fields) !== 3 || $fields[2] === '') {
            return;
        }
        [$added, $removed, $path] = $fields;

        $binary = $added === '-' && $removed === '-';
        if (! $binary && (! ctype_digit($added) || ! ctype_digit($removed))) {
            return;
        }

        $this->totalFiles++;
        if ($binary) {
            $this->binaryCount++;
        } else {
            $this->totalAdded += (int) $added;
            $this->totalRemoved += (int) $removed;
        }

        if (SecretPatterns::matches($path)) {
            $this->secretCount++;

            return;
        }

        $this->kept[] = [
            'path'    => $path,
            'added'   => $binary ? null : (int) $added,
            'removed' => $binary ? null : (int) $removed,
            'binary'  => $binary,
        ];
        if (count($this->kept) >= 2 * self::KEEP) {
            $this->trim();
        }
    }

    /** Keep only the KEEP largest, in their order. */
    private function trim(): void
    {
        usort($this->kept, static function (array $a, array $b): int {
            $sizeA = ($a['added'] ?? 0) + ($a['removed'] ?? 0);
            $sizeB = ($b['added'] ?? 0) + ($b['removed'] ?? 0);

            return $sizeB <=> $sizeA ?: strcmp($a['path'], $b['path']);
        });
        if (count($this->kept) > self::KEEP) {
            $this->kept = array_slice($this->kept, 0, self::KEEP);
        }
    }
}
