<?php

namespace Tests\Unit\Notes;

use ClarionApp\ProjectPortfolio\Git\StatusParser;
use ClarionApp\ProjectPortfolio\Notes\UncommittedStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\GitRepoBuilder;

/**
 * Each uncommitted status entry is `new`, `modified` or `deleted`, decided
 * in one fixed order, the work tree column (Y) first because it says what
 * is on disk now: `?` is new; Y = D is deleted; Y = A (intent to add) is
 * new; X = A is new; X = D is deleted; anything else is modified.
 */
class UncommittedStatusTest extends TestCase
{
    private ?GitRepoBuilder $builder = null;

    protected function tearDown(): void
    {
        $this->builder?->cleanup();
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> type, X, Y, expected */
    public static function entries(): array
    {
        return [
            'untracked'                         => ['?', '', '', 'new'],
            'AM: added, then edited'            => ['1', 'A', 'M', 'new'],
            'AD: added, then removed from disk' => ['1', 'A', 'D', 'deleted'],
            '.D: removed from disk'             => ['1', '.', 'D', 'deleted'],
            'D.: removed and staged'            => ['1', 'D', '.', 'deleted'],
            'MM: edited, staged, edited again'  => ['1', 'M', 'M', 'modified'],
            '.A: intent to add'                 => ['1', '.', 'A', 'new'],
            'A.: added and staged'              => ['1', 'A', '.', 'new'],
            '.M: edited'                        => ['1', '.', 'M', 'modified'],
            'M.: edited and staged'             => ['1', 'M', '.', 'modified'],
            'MD: staged edit, then removed'     => ['1', 'M', 'D', 'deleted'],
            '.T: type changed'                  => ['1', '.', 'T', 'modified'],
            'rename entry'                      => ['2', 'R', '.', 'modified'],
            'unmerged UU'                       => ['u', 'U', 'U', 'modified'],
        ];
    }

    #[DataProvider('entries')]
    #[Test]
    public function each_entry_is_mapped_in_the_fixed_order(string $type, string $x, string $y, string $expected): void
    {
        $entry = ['type' => $type, 'path' => 'some/file.txt', 'staged' => $x, 'worktree' => $y];

        $this->assertSame($expected, UncommittedStatus::of($entry));
    }

    #[Test]
    public function the_entries_a_real_repository_reports_are_mapped_as_named(): void
    {
        $this->builder = new GitRepoBuilder();
        $dir = $this->builder->repo('statuses');
        $this->builder->commit($dir, 'tracked files', [
            'gone.txt'    => "gone\n",
            'staged-rm.txt' => "rm\n",
            'edited.txt'  => "one\n",
        ]);

        // AM, AD, .D, D., MM, .A and ? in one work tree.
        file_put_contents($dir.'/am.txt', "a\n");
        $this->git($dir, ['add', 'am.txt']);
        file_put_contents($dir.'/am.txt', "a\nb\n");

        file_put_contents($dir.'/ad.txt', "a\n");
        $this->git($dir, ['add', 'ad.txt']);
        unlink($dir.'/ad.txt');

        unlink($dir.'/gone.txt');
        $this->git($dir, ['rm', '-q', 'staged-rm.txt']);

        file_put_contents($dir.'/edited.txt', "two\n");
        $this->git($dir, ['add', 'edited.txt']);
        file_put_contents($dir.'/edited.txt', "three\n");

        file_put_contents($dir.'/intent.txt', "i\n");
        $this->git($dir, ['add', '-N', 'intent.txt']);

        file_put_contents($dir.'/untracked.txt', "u\n");

        $status = (new StatusParser())->parse($this->git($dir, [
            'status', '--porcelain=v2', '--branch', '-z', '--ignore-submodules=all', '--no-renames', '--untracked-files=normal',
        ]));

        $mapped = [];
        $letters = [];
        foreach ($status['entries'] as $entry) {
            $mapped[$entry['path']] = UncommittedStatus::of($entry);
            $letters[$entry['path']] = $entry['staged'].$entry['worktree'];
        }
        ksort($mapped);
        ksort($letters);

        $this->assertSame([
            'ad.txt'        => 'AD',
            'am.txt'        => 'AM',
            'edited.txt'    => 'MM',
            'gone.txt'      => '.D',
            'intent.txt'    => '.A',
            'staged-rm.txt' => 'D.',
            'untracked.txt' => '',
        ], $letters, 'premise: git reports the letters each case is about');

        $this->assertSame([
            'ad.txt'        => 'deleted',
            'am.txt'        => 'new',
            'edited.txt'    => 'modified',
            'gone.txt'      => 'deleted',
            'intent.txt'    => 'new',
            'staged-rm.txt' => 'deleted',
            'untracked.txt' => 'new',
        ], $mapped);
    }

    /** Plain git run by the test, with the builder's settings (hooks and fsmonitor off, no user config). */
    private function git(string $dir, array $args): string
    {
        $process = new Process(
            array_merge(['git', '-c', 'core.hooksPath=/dev/null', '-c', 'core.fsmonitor=false'], $args),
            $dir,
            ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null'],
        );
        $process->mustRun();

        return $process->getOutput();
    }
}
