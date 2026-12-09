<?php

namespace Tests\RealDatabase\Concerns;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ModelStandIn\ModelStandIn;

/**
 * Change-note work on MariaDB, for a class that also uses
 * DescribesOnTheRealQueue and Forks: plain projects that owe a change
 * note and nothing else, built through the real paths in the past (added
 * over HTTP and checked through the queue, described by a describe sweep
 * and the queue, changed, and seen by `project-portfolio:scan`), so the
 * forked workers that follow run on the real clock; and the work each
 * request the stand-in received was for.
 */
trait NotesOnTheRealQueue
{
    /** How every change-note request's instructions begin. */
    protected const NOTE_INSTRUCTIONS_START = 'You write short change notes for the owner of a software project.';

    /** @var array<string, string> project name => id, for the projects owedProjects() made */
    private array $owedNames = [];

    /**
     * $count plain projects owned by $owner that owe a change note: added
     * and checked at $past (a README with a unique marker and a docs/
     * folder), described by the describe sweep a minute later (the
     * stand-in's current answer), then given a new file in docs/ (the
     * README and top-level names unchanged, so no description is due) and
     * seen by a scan 20 minutes after $past. The clock is real again
     * afterwards.
     *
     * @return list<string> their ids, in the order added
     */
    protected function owedProjects(int $count, User $owner, Carbon $past): array
    {
        $ids = [];
        $dirs = [];
        try {
            for ($i = 0; $i < $count; $i++) {
                Carbon::setTestNow($past->copy()->addSeconds($i));
                $name = 'owed-'.Str::lower(Str::random(10));
                $dir = $this->describeFixtures->plainDir($name);
                $marker = 'Marker '.Str::random(12).'.';
                file_put_contents($dir.'/README.md', $marker."\n");
                mkdir($dir.'/docs');
                file_put_contents($dir.'/docs/index.txt', "Index.\n");

                $response = $this->actingAs($owner)->postJson('/api/clarion-app/project-portfolio/projects', ['path' => $dir]);
                $response->assertStatus(201, (string) $response->getContent());
                $this->workTheQueueOnce();
                $id = (string) $response->json('id');
                $this->describeMarkers[$marker] = $id;
                $this->owedNames[$name] = $id;
                $ids[] = $id;
                $dirs[] = $dir;
            }

            for ($run = 1; DB::table('project_portfolio_projects')->whereIn('id', $ids)->whereNull('description')->exists(); $run++) {
                $this->assertLessThanOrEqual(3, $run, 'premise: the setup runs describe every project');
                Carbon::setTestNow($past->copy()->addMinutes($run));
                $this->assertSame('queued', self::sweep(), 'premise: a describe run starts');
                for ($jobs = 0; DB::table('jobs')->count() > 0; $jobs++) {
                    $this->assertLessThan(60, $jobs, 'premise: the queue drains');
                    $this->workTheQueueOnce();
                }
            }

            foreach ($dirs as $dir) {
                file_put_contents($dir.'/docs/change.txt', "Changed.\n");
            }
            Carbon::setTestNow($past->copy()->addMinutes(20));
            $this->assertSame(0, Artisan::call('project-portfolio:scan'));
            foreach ($ids as $id) {
                $row = DB::table('project_portfolio_locations')->where('node_id', self::NODE_A)->where('project_id', $id)->first();
                $this->assertNotNull($row, 'premise: a location row');
                $this->assertNotNull($row->note_owed_since, 'premise: a change note is owed');
                $this->assertSame($row->material_fingerprint, DB::table('project_portfolio_projects')->where('id', $id)->value('description_fingerprint'), 'premise: no description is due');
            }
        } finally {
            Carbon::setTestNow();
        }

        return $ids;
    }

    /**
     * The work each request $standIn received from the $from-th on was
     * for, in the order the requests started: [kind, project id], kind
     * `note` or `description`.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function requestedWork(ModelStandIn $standIn, int $from = 0): array
    {
        $requests = $standIn->requests();
        usort($requests, static fn (array $a, array $b): int => $a['started_at'] <=> $b['started_at']);

        return array_map(function (array $request): array {
            $text = implode("\n", array_map(static fn (array $m): string => (string) ($m['content'] ?? ''), $request['messages'] ?? []));
            if (str_starts_with((string) ($request['messages'][0]['content'] ?? ''), self::NOTE_INSTRUCTIONS_START)) {
                $this->assertSame(1, preg_match('/^Name: (owed-[a-z0-9]+)$/m', $text, $m), 'a note request names one project');
                $this->assertArrayHasKey($m[1], $this->owedNames, 'the note request is for a known project');

                return ['note', $this->owedNames[$m[1]]];
            }
            $this->assertSame(1, preg_match('/Marker [A-Za-z0-9]+\./', $text, $m), 'a description request carries one README marker');
            $this->assertArrayHasKey($m[0], $this->describeMarkers, 'the description request is for a known project');

            return ['description', $this->describeMarkers[$m[0]]];
        }, array_slice($requests, $from));
    }

    /**
     * The project ids of the $kind requests in $work, sorted.
     *
     * @param list<array{0: string, 1: string}> $work
     * @return list<string>
     */
    protected static function idsOf(array $work, string $kind): array
    {
        $ids = array_values(array_map(
            static fn (array $piece): string => $piece[1],
            array_filter($work, static fn (array $piece): bool => $piece[0] === $kind),
        ));
        sort($ids);

        return $ids;
    }

    /** @return array<string, int> the ledger rows counted after $since, by kind */
    protected static function countedByWorkSince(Carbon $since): array
    {
        $counts = DB::table('project_portfolio_description_requests')
            ->where('counted_at', '>', $since)
            ->selectRaw('work, count(*) as n')
            ->groupBy('work')
            ->pluck('n', 'work')
            ->map(static fn ($n): int => (int) $n)
            ->all();
        ksort($counts);

        return $counts;
    }
}
