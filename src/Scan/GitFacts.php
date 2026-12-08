<?php

namespace ClarionApp\ProjectPortfolio\Scan;

use ClarionApp\ProjectPortfolio\Support\TextCut;
use ClarionApp\ProjectPortfolio\Git\StatusParser;

/**
 * R6: the git facts, computed from the runner's raw output (pure apart
 * from the `lstat`s of the status entry paths, which are never opened).
 *
 * - The uncommitted count is the number of status entries, as git
 *   reports them (secret files are counted, never opened).
 * - `U` is the newest `lstat` mtime among the entries that are regular
 *   files inside the project (none: undefined), capped at now.
 * - The last commit time is capped at now (a future committer date
 *   cannot push a project into the future).
 */
final class GitFacts
{
    /**
     * @return array{
     *     branch: ?string, detached: bool, hasUpstream: bool, ahead: ?int, behind: ?int,
     *     uncommitted: int, uncommittedMtimeTs: ?int, uncommittedPart: string,
     *     lastCommitAtTs: ?int, lastCommitSubject: ?string,
     *     commits7d: ?int, commits30d: ?int
     * }
     */
    public static function of(
        string $projectPath,
        string $statusRaw,
        ?string $lastCommitRaw,
        ?int $commits7d,
        ?int $commits30d,
    ): array {
        $state = (new StatusParser())->parse($statusRaw);
        $entries = $state['entries'];
        $now = now()->getTimestamp();

        $uncommittedMtimeTs = null;
        foreach ($entries as $entry) {
            $st = @lstat($projectPath.'/'.$entry['path']);
            if ($st === false || (($st['mode'] & 0170000) !== 0100000)) {
                continue; // a deletion, a rename target or anything not a regular file
            }
            $mtime = min((int) $st['mtime'], $now);
            $uncommittedMtimeTs = $uncommittedMtimeTs === null ? $mtime : max($uncommittedMtimeTs, $mtime);
        }

        $lastCommitAtTs = null;
        $lastCommitSubject = null;
        if ($lastCommitRaw !== null) {
            $parts = explode("\0", $lastCommitRaw, 3);
            if (count($parts) === 3) {
                $lastCommitAtTs = min((int) $parts[1], $now);
                $lastCommitSubject = $parts[2];
            }
        }

        return [
            'branch'             => TextCut::cut($state['branch'], 255), // the stored cut, so comparisons with the record agree
            'detached'           => $state['detached'],
            'hasUpstream'        => $state['upstream'] !== null,
            'ahead'              => $state['ahead'],
            'behind'             => $state['behind'],
            'uncommitted'        => count($entries),
            'uncommittedMtimeTs' => $uncommittedMtimeTs,
            'uncommittedPart'    => Fingerprint::uncommittedPart($projectPath, $entries),
            'lastCommitAtTs'     => $lastCommitAtTs,
            'lastCommitSubject'  => $lastCommitSubject,
            'commits7d'          => $commits7d,
            'commits30d'         => $commits30d,
        ];
    }
}
