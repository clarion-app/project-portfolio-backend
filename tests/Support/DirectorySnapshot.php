<?php

namespace Tests\Support;

use RuntimeException;

/**
 * An immutable snapshot of a directory tree: every entry (recursively,
 * including .git) is recorded with its type, lstat size/mtime/ctime, the
 * SHA-256 of regular files, and the target of symlinks. Symlinks are not
 * followed. Two snapshots compare equal when they record the same entries with
 * the same values; diff() lists the differences in a readable form.
 */
class DirectorySnapshot
{
    /** @var array<string, array{type:string,size:int,mtime:int,ctime:int,sha256:string|null,target:string|null}> */
    private array $entries = [];

    public function __construct(string $dir)
    {
        if (!is_dir($dir)) {
            throw new RuntimeException("not a directory: {$dir}");
        }

        $this->walk(rtrim($dir, '/'), '');
    }

    /** @return array<string, array> the recorded entries, keyed by relative path */
    public function entries(): array
    {
        return $this->entries;
    }

    public function has(string $relativePath): bool
    {
        return isset($this->entries[$relativePath]);
    }

    public function equals(self $other): bool
    {
        return $this->diff($other) === [];
    }

    /** @return list<string> the differences, one readable line each (empty when equal) */
    public function diff(self $other): array
    {
        $diffs = [];
        $paths = array_unique(array_merge(array_keys($this->entries), array_keys($other->entries)));

        foreach ($paths as $path) {
            $a = $this->entries[$path] ?? null;
            $b = $other->entries[$path] ?? null;

            if ($a === null) {
                // Present in $other, absent here: removed.
                $diffs[] = "removed: {$path}";
                continue;
            }
            if ($b === null) {
                // Present here, absent in $other: added.
                $diffs[] = "added: {$path}";
                continue;
            }

            foreach (['type', 'size', 'mtime', 'ctime', 'sha256', 'target'] as $field) {
                if ($a[$field] !== $b[$field]) {
                    $diffs[] = "changed: {$path} {$field} ".self::show($a[$field]).' -> '.self::show($b[$field]);
                }
            }
        }

        sort($diffs);

        return $diffs;
    }

    private static function show(mixed $value): string
    {
        return $value === null ? 'null' : (string) $value;
    }

    private function walk(string $abs, string $rel): void
    {
        $names = scandir($abs) ?: [];

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $absPath = $abs.'/'.$name;
            $relPath = $rel === '' ? $name : $rel.'/'.$name;
            $info = lstat($absPath);

            $entry = [
                'type'   => $this->typeOf($info['mode']),
                'size'   => (int) $info['size'],
                'mtime'  => (int) $info['mtime'],
                'ctime'  => (int) $info['ctime'],
                'sha256' => null,
                'target' => null,
            ];

            if ($entry['type'] === 'file') {
                $entry['sha256'] = hash_file('sha256', $absPath);
            } elseif ($entry['type'] === 'symlink') {
                $entry['target'] = readlink($absPath);
            }

            $this->entries[$relPath] = $entry;

            if ($entry['type'] === 'dir') {
                $this->walk($absPath, $relPath);
            }
        }
    }

    private function typeOf(int $mode): string
    {
        return match ($mode & 0170000) {
            0040000 => 'dir',
            0100000 => 'file',
            0120000 => 'symlink',
            0010000 => 'fifo',
            0020000 => 'char',
            0060000 => 'block',
            0140000 => 'socket',
            default => 'other',
        };
    }
}
