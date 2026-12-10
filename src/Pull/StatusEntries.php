<?php

namespace ClarionApp\ProjectPortfolio\Pull;

/**
 * The paths of `status --porcelain=v2 -z --untracked-files=no` output: every
 * tracked path with a staged or an unstaged change (ordinary `1`, renamed
 * or copied `2` with its original path, unmerged `u`).
 */
final class StatusEntries
{
    /** @return list<string> */
    public static function paths(string $output): array
    {
        $records = explode("\0", $output);
        $paths = [];

        for ($i = 0, $n = count($records); $i < $n; $i++) {
            $record = $records[$i];
            if ($record === '') {
                continue;
            }

            $type = $record[0];
            if ($type === '1') {
                $fields = explode(' ', $record, 9);
                if (count($fields) === 9 && $fields[1] !== '..') {
                    $paths[] = $fields[8];
                }
            } elseif ($type === '2') {
                $fields = explode(' ', $record, 10);
                if (count($fields) === 10) {
                    $paths[] = $fields[9];
                }
                // The original path follows as its own record.
                if (isset($records[$i + 1]) && $records[$i + 1] !== '') {
                    $paths[] = $records[$i + 1];
                }
                $i++;
            } elseif ($type === 'u') {
                $fields = explode(' ', $record, 11);
                if (count($fields) === 11) {
                    $paths[] = $fields[10];
                }
            }
        }

        return $paths;
    }
}
