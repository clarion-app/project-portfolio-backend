<?php

namespace ClarionApp\ProjectPortfolio\Git;

/**
 * Parses `status --porcelain=v2 --branch -z` output into the facts a check
 * needs: the branch, the HEAD oid (or `(initial)`), whether HEAD is
 * detached, the upstream (if any), the ahead/behind counts (if there is an
 * upstream), and the status entries (ordinary, rename/copy, unmerged,
 * untracked). Pure — it reads only the string it is given.
 *
 * With `-z` every header line and every entry is NUL-terminated; a rename
 * (type 2) entry is followed by its original path as the next unit.
 */
final class StatusParser
{
    /**
     * @return array{branch:?string, oid:?string, detached:bool, upstream:?string, ahead:?int, behind:?int, entries:list<array{type:string, path:string, staged:string, worktree:string, typechange:string, submodules:int, staged_mode:string, worktree_mode:string, staged_oid:string, worktree_oid:string, upstream:string, score:int, renamed_to:string}>}
     */
    public function parse(string $porcelainV2Z): array
    {
        $result = [
            'branch'   => null,
            'oid'      => null,
            'detached' => false,
            'upstream' => null,
            'ahead'    => null,
            'behind'   => null,
            'entries'  => [],
        ];
        $initial = false;

        $chunks = array_values(array_filter(
            explode("\0", $porcelainV2Z),
            static fn (string $chunk): bool => $chunk !== '',
        ));

        $count = count($chunks);
        for ($i = 0; $i < $count; $i++) {
            $chunk = $chunks[$i];

            if (str_starts_with($chunk, '#')) {
                // Header lines (one or more per NUL-terminated unit).
                foreach (explode("\n", $chunk) as $line) {
                    $this->parseHeaderLine($line, $result);
                    if (str_contains($line, '(initial)')) {
                        $initial = true;
                    }
                }
                continue;
            }

            $entry = $this->parseEntry($chunk, $chunks[$i + 1] ?? null);
            $result['entries'][] = $entry;
            if ($entry['type'] === '2') {
                $i++; // the original path is the next unit
            }
        }

        if ($initial) {
            // An unborn branch reports `# branch.head <name>`; it has no
            // oid. The branch keeps its name (DM: null only when detached).
            $result['oid'] = null;
            $result['detached'] = false;
        } elseif ($result['oid'] !== null && $result['branch'] === null) {
            $result['detached'] = true;
        }

        return $result;
    }

    private function parseHeaderLine(string $line, array &$result): void
    {
        if (str_starts_with($line, '# branch.oid ')) {
            $oid = trim(substr($line, strlen('# branch.oid ')));
            if ($oid !== '(initial)') {
                $result['oid'] = $oid;
            }
            return;
        }
        if (str_starts_with($line, '# branch.head ')) {
            $head = trim(substr($line, strlen('# branch.head ')));
            // A detached HEAD reports `# branch.head (detached)`; the branch is
            // then null (the oid line carries the real oid).
            if ($head !== '(detached)') {
                $result['branch'] = $head;
            }
            return;
        }
        if (str_starts_with($line, '# branch.upstream ')) {
            $result['upstream'] = trim(substr($line, strlen('# branch.upstream ')));
            return;
        }
        if (str_starts_with($line, '# branch.ab ')) {
            $parts = explode(' ', trim(substr($line, strlen('# branch.ab '))));
            $result['ahead'] = self::signedCount($parts[0] ?? null);
            $result['behind'] = self::signedCount($parts[1] ?? null);
        }
    }

    /** `+2` → 2, `-0` → 0, `?` or absent → null. */
    private static function signedCount(?string $value): ?int
    {
        if ($value === null || $value === '?') {
            return null;
        }

        return (int) ltrim($value, '+-');
    }

    /**
     * One status entry. A type 2 (rename/copy) entry carries its original
     * path as the next NUL-terminated unit ($original, when given).
     */
    private function parseEntry(string $chunk, ?string $original): array
    {
        $entry = [
            'type'         => $chunk[0],
            'path'         => '',
            'staged'       => '',
            'worktree'     => '',
            'typechange'   => '',
            'submodules'   => 0,
            'staged_mode'  => '',
            'worktree_mode' => '',
            'staged_oid'   => '',
            'worktree_oid' => '',
            'upstream'     => '',
            'score'        => 0,
            'renamed_to'   => '',
        ];

        if ($entry['type'] === '?') {
            $entry['path'] = substr($chunk, 2);
            return $entry;
        }

        if ($entry['type'] === 'u') {
            // `u <XY> <N...> <m1> <m2> <m3> <mH> <oid1> <oid2> <oid3> <path>`
            $fields = explode(' ', $chunk, 11);
            if (count($fields) < 11) {
                return $entry;
            }
            $entry['staged'] = self::flagAt($fields[1], 0);
            $entry['worktree'] = self::flagAt($fields[1], 1);
            $entry['staged_mode'] = $fields[4];
            $entry['worktree_mode'] = $fields[5];
            $entry['staged_oid'] = $fields[7];
            $entry['worktree_oid'] = $fields[8];
            $entry['path'] = $fields[10];
            return $entry;
        }

        if ($entry['type'] === '2') {
            // `2 <XY> <N...> <m1> <m2> <m3> <oid1> <oid2> <R<score>> <path>`;
            // the original path is the next NUL-terminated unit.
            $fields = explode(' ', $chunk, 10);
            if (count($fields) < 10) {
                return $entry;
            }
            $entry['staged'] = self::flagAt($fields[1], 0);
            $entry['worktree'] = self::flagAt($fields[1], 1);
            $entry['staged_mode'] = $fields[4];
            $entry['worktree_mode'] = $fields[5];
            $entry['staged_oid'] = $fields[7];
            $entry['score'] = (int) ltrim($fields[8], 'RC');
            $entry['path'] = $fields[9];
            $entry['renamed_to'] = (string) $original;
            return $entry;
        }

        // Type 1 (ordinary): `1 <XY> <N...> <m1> <m2> <m3> <oid1> <oid2> <path>`
        $fields = explode(' ', $chunk, 9);
        if (count($fields) < 9) {
            return $entry;
        }
        $entry['staged'] = self::flagAt($fields[1], 0);
        $entry['worktree'] = self::flagAt($fields[1], 1);
        $entry['staged_mode'] = $fields[4];
        $entry['worktree_mode'] = $fields[5];
        $entry['staged_oid'] = $fields[7];
        $entry['path'] = $fields[8];

        return $entry;
    }

    private static function flagAt(string $xy, int $position): string
    {
        return $xy[$position] ?? '';
    }
}
