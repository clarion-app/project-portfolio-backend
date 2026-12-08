<?php

namespace Tests\Feature\Scan;

use Carbon\Carbon;
use Symfony\Component\Process\Process;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Q-E1: each R9 check-error code, from its real failure path through the
 * scheduled scan (the sweep, `runScan()`). The baseline is a successful
 * check (the add's queued check); the failure is then made on disk (or in
 * the configuration) and the sweep records it. The error is stored as the
 * code and its fixed sentence only (255 characters or fewer, and no path,
 * user or node id); the previously stored facts are kept;
 * `consecutive_failures` counts the failures; and the next successful check
 * clears the error and resets the count.
 */
class CheckErrorsTest extends TestCase
{
    use ScanChecks;

    /** The R9 fixed sentences (all ten codes). */
    private const SENTENCES = [
        'git_missing'        => 'The git program is not available on this node.',
        'git_timeout'        => 'A git command on this project took too long and was stopped.',
        'git_failed'         => 'Git could not read this repository.',
        'git_unsafe_config'  => 'This repository\'s git configuration is not safe to use.',
        'git_outside_allowed' => 'This repository\'s data lies outside the allowed locations.',
        'git_unsafe_command' => 'This git command is not allowed.',
        'outside_allowed'    => 'The project path lies outside the locations this node allows.',
        'relocated'          => 'The project directory was moved or replaced by a link.',
        'unreadable'         => 'That directory cannot be read. The operating system account that runs Clarion\'s background work needs read access to it.',
        'check_timeout'      => 'Checking this project took too long and was stopped.',
    ];

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_a_missing_git_binary_is_git_missing(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir); // the baseline, with the real git
        $this->assertNull($this->locationRow($this->lastProjectId)['error_code'], 'the baseline is clean');

        config(['project-portfolio.git_binary' => $this->fixtures->root().'/no-such-git-binary']);
        $this->dueScan();

        $this->assertStoredError('git_missing', $dir);
    }

    public function test_a_git_that_sleeps_past_the_timeout_is_git_timeout(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-sleep')]);
        config(['project-portfolio.git_timeout_seconds' => 2]);
        $this->dueScan();

        $this->assertStoredError('git_timeout', $dir);
    }

    public function test_a_corrupt_repository_is_git_failed_and_consecutive_failures_count(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);
        $baseline = $this->projectRow($this->lastProjectId);

        file_put_contents($dir.'/.git/HEAD', str_repeat('0', 40)."\n"); // corrupt
        $this->dueScan();
        $this->assertStoredError('git_failed', $dir);
        $this->assertSame(1, (int) $this->locationRow($this->lastProjectId)['consecutive_failures'], 'the first failure counts');

        $this->dueScan(); // a second consecutive failure
        $this->assertSame(2, (int) $this->locationRow($this->lastProjectId)['consecutive_failures'], 'consecutive failures count');

        // The previously stored facts are kept.
        $row = $this->projectRow($this->lastProjectId);
        $this->assertSame($baseline['git_branch'], $row['git_branch'], 'the stored facts are kept');
        $this->assertSame($baseline['git_last_commit_subject'], $row['git_last_commit_subject'], 'the stored facts are kept');
    }

    public function test_a_mode_000_directory_is_unreadable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root; a mode-000 directory is still readable');
        }

        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $this->fixtures->chmod000($dir);
        $this->dueScan();

        $this->assertStoredError('unreadable', $dir);
        // Spec US2 scenario 6: the first check shows the same sentence as the add refusal.
        $this->assertSame(
            \ClarionApp\ProjectPortfolio\Portfolio\PathRefusal::Unreadable->message(),
            $this->locationRow($this->lastProjectId)['error_message'],
            'the check\'s unreadable sentence is the add refusal\'s',
        );
    }

    public function test_a_git_directory_git_cannot_read_is_git_failed_not_plain(): void
    {
        // Edge case "repository owned by another account": git reads it or
        // the project shows a plain error; it never silently turns plain.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('running as root; a mode-000 directory is still readable');
        }

        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);
        $this->assertSame('git', $this->projectRow($this->lastProjectId)['kind']);

        chmod($dir.'/.git', 0);
        try {
            $this->dueScan();
        } finally {
            chmod($dir.'/.git', 0700);
        }

        $this->assertStoredError('git_failed', $dir);
        $this->assertSame('git', $this->projectRow($this->lastProjectId)['kind'], 'the kind and facts are kept');
    }

    public function test_allowed_roots_narrowed_after_the_add_is_outside_allowed_and_the_project_is_kept(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $other = $this->fixtures->plainDir('other');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);

        $this->allowRoots($other); // narrow the roots: the project's path is no longer allowed
        $this->dueScan();

        $this->assertStoredError('outside_allowed', $dir);
        $this->assertNotNull($this->projectRow($this->lastProjectId), 'the project is kept (not removed)');
    }

    public function test_the_directory_replaced_by_a_link_is_relocated_by_lstat(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $other = $this->fixtures->plainDir('other');
        file_put_contents($other.'/x.txt', 'x');
        $this->allowRoots($dir, $other);
        $this->addAndCheck($dir);

        $this->rm($dir); // remove the directory
        $this->fixtures->symlink($this->fixtures->root(), 'repo', $other); // root/repo -> $other (an allowed directory)
        $this->dueScan();

        $this->assertStoredError('relocated', $dir);
    }

    public function test_the_directory_replaced_by_a_link_out_of_the_roots_is_relocated_not_outside_allowed(): void
    {
        // SCAN steps 1-2: containment is judged on the stored path, so a
        // folder moved out of the roots and linked back reads "moved".
        $in = $this->fixtures->root().'/in';
        mkdir($in.'/repo', 0700, true);
        file_put_contents($in.'/repo/a.txt', 'a');
        $dir = $in.'/repo';
        $outside = $this->fixtures->plainDir('outside');
        file_put_contents($outside.'/x.txt', 'x');
        $this->allowRoots($in);
        $this->addAndCheck($dir);

        $this->rm($dir);
        $this->fixtures->symlink($in, 'repo', $outside); // in/repo -> $outside (not allowed)
        $this->dueScan();

        $this->assertStoredError('relocated', $dir);
    }

    public function test_a_parent_directory_replaced_by_a_link_is_relocated_by_realpath(): void
    {
        $parent = $this->fixtures->root().'/parent';
        mkdir($parent, 0700, true);
        $dir = $parent.'/repo';
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/a.txt', 'a');
        $target = $this->fixtures->root().'/parent-target';
        mkdir($target.'/repo', 0700, true);
        file_put_contents($target.'/repo/a.txt', 'a');
        $this->allowRoots($this->fixtures->root());
        $this->addAndCheck($dir);

        $this->rm($parent); // remove the parent
        $this->fixtures->symlink($this->fixtures->root(), 'parent', $target); // root/parent -> $target
        $this->dueScan();

        $this->assertStoredError('relocated', $dir);
    }

    public function test_a_gitfile_pointing_outside_the_roots_is_git_outside_allowed(): void
    {
        $allowed = $this->fixtures->root().'/allowed';
        mkdir($allowed, 0700, true);
        $dir = $allowed.'/repo';
        $this->gitRepoAt($dir); // a valid repository under $allowed
        $outside = $this->fixtures->gitRepo('outside'); // a repository outside $allowed
        $this->allowRoots($allowed);
        $this->addAndCheck($dir); // the baseline succeeds (the repository is under $allowed)

        $this->rm($dir.'/.git');
        file_put_contents($dir.'/.git', "gitdir: {$outside}/.git\n"); // a gitfile pointing outside the roots
        $this->dueScan();

        $this->assertStoredError('git_outside_allowed', $dir);
    }

    public function test_the_deadline_passing_during_listing_is_check_timeout(): void
    {
        $dir = $this->fixtures->plainDir('plain');
        // Many files, so the stored facts (the file count) are meaningful.
        for ($i = 0; $i < 5000; $i++) {
            file_put_contents($dir."/f{$i}.txt", (string) $i);
        }
        $this->allowRoots($dir);
        $this->addAndCheck($dir); // the baseline (check_seconds 20)
        $baseline = $this->projectRow($this->lastProjectId);

        // A git that blocks past the per-project deadline: the listing is a
        // git process, so it is stopped at the check_seconds deadline and the
        // check records check_timeout (not git_timeout: the deadline passed).
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-sleep')]);
        config(['project-portfolio.check_seconds' => 1]);
        config(['project-portfolio.git_timeout_seconds' => 1]);
        $this->dueScan();

        $this->assertStoredError('check_timeout', $dir);
        $this->assertSame((int) $baseline['file_count'], (int) $this->projectRow($this->lastProjectId)['file_count'], 'the stored facts are kept');
    }

    public function test_the_next_successful_check_clears_the_error_and_resets_the_count(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allowRoots($dir);
        $this->addAndCheck($dir);
        $originalHead = (string) file_get_contents($dir.'/.git/HEAD');

        file_put_contents($dir.'/.git/HEAD', str_repeat('0', 40)."\n"); // corrupt
        $this->dueScan();
        $this->assertStoredError('git_failed', $dir);
        $this->assertSame(1, (int) $this->locationRow($this->lastProjectId)['consecutive_failures']);

        file_put_contents($dir.'/.git/HEAD', $originalHead); // repair
        $this->dueScan();

        $row = $this->locationRow($this->lastProjectId);
        $this->assertNull($row['error_code'], 'the next successful check clears the error');
        $this->assertSame(0, (int) $row['consecutive_failures'], 'the next successful check resets the count');
    }

    // ------------------------------------------------------------------

    /** Advance the clock just past the location's next_check_at and run the sweep. */
    private function dueScan(): void
    {
        $loc = $this->locationRow($this->lastProjectId);
        $next = Carbon::parse((string) $loc['next_check_at']);
        Carbon::setTestNow($next->addMinute());
        $this->runScan();
    }

    /** Assert the location row holds $code and its fixed sentence (255 or fewer, no path). */
    private function assertStoredError(string $code, string $path): void
    {
        $row = $this->locationRow($this->lastProjectId);
        $this->assertSame($code, $row['error_code'], "the check records {$code}");
        $this->assertSame(self::SENTENCES[$code], $row['error_message'], 'the error message is the fixed sentence');
        $this->assertLessThanOrEqual(255, strlen((string) $row['error_message']), 'the sentence is 255 characters or fewer');
        $this->assertStringNotContainsString($path, (string) $row['error_message'], 'no path in the sentence');
        $this->assertNotNull($row['last_checked_at'], 'a failed check still sets last_checked_at');
    }

    /** A git repository (branch main, one committed file) at $path. */
    private function gitRepoAt(string $path): void
    {
        mkdir($path, 0700, true);
        $env = [
            'GIT_AUTHOR_NAME'     => 'Fixture Author',
            'GIT_AUTHOR_EMAIL'    => 'fixture@example.test',
            'GIT_COMMITTER_NAME'  => 'Fixture Author',
            'GIT_COMMITTER_EMAIL' => 'fixture@example.test',
            'GIT_AUTHOR_DATE'     => '2026-01-01T00:00:00Z',
            'GIT_COMMITTER_DATE'  => '2026-01-01T00:00:00Z',
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_SYSTEM'   => '/dev/null',
        ];
        file_put_contents($path.'/README.md', 'hello');
        foreach ([['git', 'init', '-b', 'main'], ['git', 'add', '-A'], ['git', 'commit', '-m', 'initial']] as $args) {
            $process = new Process($args, $path, $env);
            $process->setTimeout(60);
            $process->mustRun();
        }
    }

    /** Remove a file or tree. */
    private function rm(string $path): void
    {
        $process = new Process(['rm', '-rf', $path]);
        $process->setTimeout(30);
        $process->mustRun();
    }
}
