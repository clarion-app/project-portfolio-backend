<?php

namespace Tests\Feature\Git;

use ClarionApp\ProjectPortfolio\Git\GitCommand;
use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\GitRepository;
use ClarionApp\ProjectPortfolio\Git\GitRunner;
use Tests\Support\ProjectFixtures;
use Tests\TestCase;

/**
 * Runner level, real failure paths (R9): a missing git binary is
 * `git_missing`; a git that sleeps past `git_timeout_seconds` is
 * `git_timeout`; a corrupt repository (HEAD pointing at a missing object) is
 * `git_failed`. The exception carries a code and a fixed sentence only —
 * never git's own output text, a path, a user id or a node id.
 */
class GitFailureTest extends TestCase
{
    /** The fixed sentences (R9): a code and a sentence, never git's text. */
    private const SENTENCES = [
        'git_missing' => 'The git program is not available on this node.',
        'git_timeout' => 'A git command on this project took too long and was stopped.',
        'git_failed' => 'Git could not read this repository.',
    ];

    private ProjectFixtures $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new ProjectFixtures();
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        parent::tearDown();
    }

    public function test_a_missing_git_binary_is_git_missing(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allow($dir);
        config(['project-portfolio.git_binary' => $this->fixtures->root().'/no-such-git-binary']);

        $runner = new GitRunner();
        $this->assertGitFailure('git_missing', fn () => $runner->run(GitCommand::status(), $dir, $this->repo($dir)));
    }

    public function test_a_git_that_sleeps_past_the_timeout_is_git_timeout(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        $this->allow($dir);
        config(['project-portfolio.git_binary' => $this->fixtures->bin('git-sleep')]);
        config(['project-portfolio.git_timeout_seconds' => 2]);

        $runner = new GitRunner();
        $start = microtime(true);
        try {
            $runner->run(GitCommand::status(), $dir, $this->repo($dir));
            $this->fail('a git that sleeps past the timeout must throw git_timeout');
        } catch (GitFailure $e) {
            $this->assertSame('git_timeout', $e->code());
            $this->assertLessThan(3.0, microtime(true) - $start, 'git_timeout fires within git_timeout_seconds + 1 s');
            $this->assertFixedSentence($e);
        }
    }

    public function test_a_corrupt_repository_is_git_failed(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        // Corrupt the repository: HEAD points at a missing object.
        file_put_contents($dir.'/.git/HEAD', str_repeat('0', 40)."\n");
        $this->allow($dir);
        config(['project-portfolio.git_binary' => 'git']);

        $runner = new GitRunner();
        $this->assertGitFailure('git_failed', fn () => $runner->run(GitCommand::status(), $dir, $this->repo($dir)));
    }

    public function test_the_exception_carries_a_code_and_fixed_sentence_never_gits_text(): void
    {
        $dir = $this->fixtures->gitRepo('repo');
        file_put_contents($dir.'/.git/HEAD', str_repeat('0', 40)."\n"); // corrupt
        $this->allow($dir);
        config(['project-portfolio.git_binary' => 'git']);

        $runner = new GitRunner();
        try {
            $runner->run(GitCommand::status(), $dir, $this->repo($dir));
            $this->fail('a corrupt repository must throw git_failed');
        } catch (GitFailure $e) {
            $this->assertSame('git_failed', $e->code());
            // The message is the fixed sentence: it is not git's own output
            // text (a corrupt repository makes git print "bad object" /
            // "fatal:"), and it carries no path, user id or node id.
            $this->assertSame(self::SENTENCES['git_failed'], $e->getMessage());
            $this->assertStringNotContainsString('bad object', $e->getMessage());
            $this->assertStringNotContainsString('fatal', $e->getMessage(), 'the sentence is fixed, not git output');
            $this->assertStringNotContainsString($dir, $e->getMessage(), 'no path in the sentence');
            $this->assertLessThanOrEqual(255, strlen($e->getMessage()));
        }
    }

    // ------------------------------------------------------------------

    private function assertGitFailure(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail("expected a {$code} failure");
        } catch (GitFailure $e) {
            $this->assertSame($code, $e->code());
            $this->assertFixedSentence($e);
        }
    }

    private function assertFixedSentence(GitFailure $e): void
    {
        $this->assertArrayHasKey($e->code(), self::SENTENCES, 'the code has a fixed sentence');
        $this->assertSame(self::SENTENCES[$e->code()], $e->getMessage(), 'the message is the fixed sentence, never git text');
        $this->assertLessThanOrEqual(255, strlen($e->getMessage()));
    }

    private function repo(string $dir): GitRepository
    {
        return new GitRepository($dir, $dir.'/.git', $dir.'/.git');
    }

    private function allow(string ...$dirs): void
    {
        config(['project-portfolio.allowed_roots' => implode(':', $dirs)]);
    }
}
