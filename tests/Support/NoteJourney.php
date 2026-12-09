<?php

namespace Tests\Support;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Notes\NoteFingerprint;
use ClarionApp\ProjectPortfolio\Notes\NoteListingCodec;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Describe\Concerns\DescribeJourney;

/**
 * The change-note journeys, driven the way production drives them, on top
 * of the description run's helpers (DescribeJourney: the stand-ins, the
 * setting over HTTP, the describe sweep, the queue, scanAt, the reads over
 * HTTP, duringTheRequest, the lane).
 *
 * A class using this trait also uses `Tests\Feature\Scan\Concerns\ScanChecks`
 * (as DescribeJourney requires) and calls stopStandIns() and the builder's
 * cleanup() in its tearDown.
 */
trait NoteJourney
{
    use DescribeJourney;

    /**
     * Allow $builder's run root, add $dir through POST /projects as $owner
     * (or a fresh user) and run its queued first check. Returns the project id.
     */
    protected function addRepo(GitRepoBuilder $builder, string $dir, ?User $owner = null): string
    {
        $this->allowRoots($builder->root());

        return $this->addAndCheck($dir, $owner);
    }

    /**
     * $minutes simulated minutes from the current clock: each one moves the
     * clock a minute on, runs a scan sweep, then a describe sweep and the
     * queue until empty. Returns each minute's describe outcome, in order.
     *
     * @return list<string>
     */
    protected function everyMinuteFor(int $minutes): array
    {
        $outcomes = [];
        for ($i = 0; $i < $minutes; $i++) {
            Carbon::setTestNow(Carbon::now('UTC')->addMinute());
            $this->runScan();
            $outcomes[] = $this->describeAndWork();
        }

        return $outcomes;
    }

    /**
     * The change-note rows of $projectId (raw rows, soft-deleted ones
     * included, oldest written first); fails when there are none unless
     * $allowEmpty.
     *
     * @return list<array<string, mixed>>
     */
    protected function notesOf(string $projectId, bool $allowEmpty = false): array
    {
        $rows = DB::table('project_portfolio_change_notes')
            ->where('project_id', $projectId)
            ->orderBy('written_at')
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
        if ($rows === [] && !$allowEmpty) {
            $this->fail("no change note for {$projectId}");
        }

        return $rows;
    }

    /**
     * The fourteen note columns of $nodeId's location row for $projectId
     * (fails when the row is absent unless $allowEmpty).
     *
     * @return array<string, mixed>|null
     */
    protected function noteColumns(string $projectId, string $nodeId = self::NODE_A, bool $allowEmpty = false): ?array
    {
        $row = $this->locationRow($projectId, $nodeId, $allowEmpty);
        if ($row === null) {
            return null;
        }

        return array_filter($row, static fn (string $column): bool => str_starts_with($column, 'note_'), ARRAY_FILTER_USE_KEY);
    }

    /** The fourteen note columns of a location row, as the migration adds them. */
    protected const NOTE_COLUMNS = [
        'note_base_kind', 'note_base_fingerprint', 'note_base_head_oid', 'note_base_branch',
        'note_base_detached', 'note_base_uncommitted_count', 'note_base_at', 'note_hour_from',
        'note_seen_fingerprint', 'note_owed_since', 'note_attempt_id', 'note_attempted_at',
        'note_failed_at', 'note_reason',
    ];

    /**
     * The note fingerprint of a git state: $entries maps each uncommitted
     * path (as git status names it, an untracked folder with its slash) to
     * new, modified or deleted. A null $branch with a head is a detached
     * head unless $detached says otherwise.
     *
     * @param array<string, string> $entries
     */
    protected static function gitNotePrint(?string $head, ?string $branch, array $entries = [], ?bool $detached = null): string
    {
        $list = [];
        foreach ($entries as $path => $status) {
            $list[] = ['status' => $status, 'path' => (string) $path];
        }

        return NoteFingerprint::git(
            $head,
            $branch === null ? null : TextCut::cut($branch, 255),
            $detached ?? ($branch === null && $head !== null),
            $list,
        );
    }

    /**
     * The files of plain directory $dir named in $paths, with their size
     * and mtime read now, as a listing.
     *
     * @param list<string> $paths
     * @return list<array{path: string, size: int, mtime: int}>
     */
    protected static function plainFiles(string $dir, array $paths): array
    {
        clearstatcache();
        $files = [];
        foreach ($paths as $path) {
            $stat = lstat($dir.'/'.$path);
            if ($stat === false) {
                throw new \RuntimeException("premise: {$path} exists in {$dir}");
            }
            $files[] = ['path' => $path, 'size' => (int) $stat['size'], 'mtime' => (int) $stat['mtime']];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * Assert the note columns of $projectId on $nodeId hold $expected
     * (column => value; a Carbon compares to the second, booleans and
     * integers are compared as such). Returns all fourteen.
     *
     * @param array<string, mixed> $expected
     * @return array<string, mixed>
     */
    protected function assertNoteColumns(string $projectId, array $expected, string $nodeId = self::NODE_A, string $context = ''): array
    {
        $columns = $this->noteColumns($projectId, $nodeId);
        foreach ($expected as $column => $value) {
            $this->assertArrayHasKey($column, $columns, "{$column} is a note column");
            $actual = $columns[$column];
            if ($value instanceof Carbon) {
                $this->assertNotNull($actual, "{$context}{$column} is set");
                $actual = Carbon::parse($actual)->toDateTimeString();
                $value = $value->toDateTimeString();
            } elseif (is_bool($value)) {
                $actual = $actual === null ? null : (bool) $actual;
            } elseif (is_int($value)) {
                $actual = $actual === null ? null : (int) $actual;
            }
            $this->assertSame($value, $actual, "{$context}{$column}");
        }

        return $columns;
    }

    /**
     * Assert a git starting point set silently at $at: the base is
     * $print with its head, branch, detached flag and non-secret
     * uncommitted count; what was seen is the same; nothing is owed.
     */
    protected function assertGitStartingPoint(
        string $projectId,
        string $print,
        ?string $head,
        ?string $branch,
        bool $detached,
        int $uncommitted,
        Carbon $at,
        string $nodeId = self::NODE_A,
        string $context = '',
    ): void {
        $this->assertNoteColumns($projectId, [
            'note_base_kind'              => 'git',
            'note_base_fingerprint'       => $print,
            'note_base_head_oid'          => $head,
            'note_base_branch'            => $branch,
            'note_base_detached'          => $detached,
            'note_base_uncommitted_count' => $uncommitted,
            'note_base_at'                => $at,
            'note_seen_fingerprint'       => $print,
            'note_owed_since'             => null,
        ], $nodeId, $context);
    }

    /**
     * Assert a plain starting point set silently at $at from $files, and
     * the stored listing of exactly those files with the same fingerprint.
     *
     * @param list<array{path: string, size: int, mtime: int}> $files
     */
    protected function assertPlainStartingPoint(string $projectId, array $files, Carbon $at, string $nodeId = self::NODE_A, string $context = ''): void
    {
        $print = NoteFingerprint::plain($files);
        $this->assertNoteColumns($projectId, [
            'note_base_kind'              => 'plain',
            'note_base_fingerprint'       => $print,
            'note_base_head_oid'          => null,
            'note_base_branch'            => null,
            'note_base_detached'          => false,
            'note_base_uncommitted_count' => null,
            'note_base_at'                => $at,
            'note_seen_fingerprint'       => $print,
            'note_owed_since'             => null,
        ], $nodeId, $context);

        $listing = $this->noteListing($projectId, $nodeId, allowEmpty: true);
        $this->assertNotNull($listing, "{$context}a plain starting point stores its listing");
        $this->assertSame($print, $listing['fingerprint'], "{$context}the listing belongs to the starting point");
        $this->assertSame($files, NoteListingCodec::decode((string) $listing['entries']), "{$context}the listing holds the files, sizes and mtimes");
        $this->assertSame(count($files), (int) $listing['entry_count'], "{$context}the listing's entry count");
        $this->assertFalse((bool) $listing['capped'], "{$context}the listing is not capped");
    }

    /**
     * The stored plain listing of $projectId on $nodeId (a raw row); fails
     * when there is none unless $allowEmpty (then null).
     */
    protected function noteListing(string $projectId, string $nodeId = self::NODE_A, bool $allowEmpty = false): ?array
    {
        $row = DB::table('project_portfolio_note_listings')
            ->where('node_id', $nodeId)
            ->where('project_id', $projectId)
            ->first();
        if ($row === null && ! $allowEmpty) {
            $this->fail("no note listing for {$projectId} on {$nodeId}");
        }

        return $row === null ? null : (array) $row;
    }
}
