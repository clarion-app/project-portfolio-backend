<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Git\FileList;

/**
 * R5: the PHP side of the file list. For every path git listed it does
 * an `lstat` (never a `stat`, never an open, never a link follow) and
 * keeps only the regular files that survive the secret-pattern
 * post-filter. An entry that ends in `/` is a nested repository: git did
 * not descend into it, and neither does Clarion (the nested repository
 * is checked in its own project). Nothing here starts or reads a file's
 * content.
 */
final class FileLister
{
    /**
     * @return list<array{path: string, size: int, mtime: int}>
     */
    public function list(string $projectPath, FileList $list): array
    {
        $files = [];

        foreach ($list->paths as $relative) {
            if (str_ends_with($relative, '/')) {
                continue; // a nested repository: one entry, not descended
            }
            if (SecretPatterns::matches($relative)) {
                continue; // defence in depth behind the pathspecs
            }

            $st = @lstat($projectPath.'/'.$relative);
            if ($st === false || (($st['mode'] & 0170000) !== 0100000)) {
                continue; // absent, a link, a FIFO or a directory: never followed
            }

            $files[] = [
                'path'  => $relative,
                'size'  => (int) $st['size'],
                'mtime' => (int) $st['mtime'],
            ];
        }

        return $files;
    }
}
