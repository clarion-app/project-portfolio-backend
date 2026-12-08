<?php

namespace ClarionApp\ProjectPortfolio\Scan;

/**
 * R5: the plain directory facts, computed from the listed regular files
 * (pure). The newest mtime is capped at now (a file with a future mtime
 * cannot push a project into the future); the fingerprint uses the raw
 * mtimes (a change must be detected exactly).
 */
final class PlainFacts
{
    /**
     * @param list<array{path: string, size: int, mtime: int}> $files
     * @return array{newestMtimeTs: ?int, fingerprint: string, fileCount: int}
     */
    public static function of(array $files): array
    {
        $newestMtimeTs = null;
        $now = now()->getTimestamp();

        foreach ($files as $file) {
            $mtime = min($file['mtime'], $now);
            $newestMtimeTs = $newestMtimeTs === null ? $mtime : max($newestMtimeTs, $mtime);
        }

        return [
            'newestMtimeTs' => $newestMtimeTs,
            'fingerprint'   => Fingerprint::plain($files),
            'fileCount'     => count($files),
        ];
    }
}
