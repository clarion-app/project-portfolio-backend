<?php

namespace Tests\Feature\Pull;

use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Scan\Concerns\ScanChecks;
use Tests\Support\HttpStandIn;
use Tests\Support\PullJourney;
use Tests\Support\PullRepoBuilder;
use Tests\Support\PullSnapshot;
use Tests\Support\StandInProcess;
use Tests\TestCase;

/**
 * The two results that carry git's own text, `fetch_failed` and
 * `update_failed`, each produced by git's real failure path with a
 * password or a token in the remote's address:
 * - `fetch_failed`: the remote's branch points at an object the remote
 *   does not have (git's upload-pack refuses it), and a remote that
 *   answers 503 to an address with a query string;
 * - `update_failed`: the user changes a file the update changes just as
 *   the merge starts (git refuses before it writes anything).
 *
 * The stored message, the Project resource, every log line and the
 * queued job carry no password, token, `user:` or query string; the
 * message is the documented fixed part followed by git's line, and at
 * most 255 characters.
 */
class PullFailureTextTest extends TestCase
{
    use ScanChecks;
    use PullJourney;

    private const TOKEN = 'ghp_Q7xR2mK9vL4nP8sT1wY6zB3cD5fG0hJ2kM4n';

    private const QUERY_SECRET = 'q5ecr3tq';

    private PullRepoBuilder $repos;

    /** @var list<HttpStandIn> */
    private array $standIns = [];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repos = new PullRepoBuilder();
        $this->usePullDefaults($this->repos);
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
        });
    }

    protected function tearDown(): void
    {
        $root = $this->repos->root();
        Carbon::setTestNow();
        $ports = [];
        foreach ($this->standIns as $standIn) {
            $ports[] = $standIn->port();
            $standIn->stop();
        }
        $this->stopStandIns();
        $this->repos->cleanup();
        $this->assertSame([], StandInProcess::leftOver($root), 'no process naming the run root is left');
        foreach ($ports as $port) {
            $this->assertSame([], StandInProcess::leftOver('127.0.0.1:'.$port), 'no process naming the stand-in\'s port is left');
        }
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> the credential put in the address */
    public static function credentials(): array
    {
        return [
            'user and password' => ['user:s3cr3t'],
            'token'             => [self::TOKEN],
        ];
    }

    #[Test]
    #[DataProvider('credentials')]
    public function a_remote_branch_pointing_at_a_missing_object_is_fetch_failed_with_gits_line(string $credential): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $missing = $this->objectTheRemoteLacks();
        file_put_contents($bare.'/refs/heads/main', $missing."\n");
        $remote = $this->stand(HttpStandIn::smartHttp($bare));

        // Control: what plain git says for the same fetch (no credential
        // in its address), and that it is a failure of the fetch itself.
        $control = $this->repos->plainGit($dir, ['fetch', $remote->url(), '+refs/heads/main:refs/remotes/origin/main']);
        $this->assertNotSame(0, $control->getExitCode(), 'premise: plain git cannot fetch it');
        $gitLine = self::firstFatal($control->getErrorOutput());
        $this->assertStringContainsString($missing, $gitLine, 'premise: git names the missing object');

        $this->repos->remoteAddress($dir, self::withCredential($remote->url(), $credential));
        $id = $this->addPullRepo($this->repos, $dir);
        $before = PullSnapshot::take($dir);

        $at = $this->pullQueuedThenWorked();

        $pull = $this->pullColumns($id);
        $this->assertSame('fetch_failed', $pull['pull_result']);
        $this->assertSame(self::pullSentence('fetch_failed', ['git' => $gitLine]), $pull['pull_message'], 'the fixed part, then git\'s line');
        $this->assertSame(1, (int) $pull['pull_failures'], 'a fetch failure backs off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());
        $this->assertStringNotContainsString($remote->hostPort(), $pull['pull_message'], 'git\'s line names no address here');
        PullSnapshot::assertUnchanged($before);
        $this->assertNothingSecret($id, $credential);
    }

    #[Test]
    #[DataProvider('credentials')]
    public function a_remote_answering_503_to_an_address_with_a_query_is_fetch_failed_without_the_query(string $credential): void
    {
        $remote = $this->stand(HttpStandIn::slow(0));
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $address = self::withCredential($remote->url(), $credential).'?sig='.self::QUERY_SECRET;
        $this->repos->remoteAddress($dir, $address);
        $id = $this->addPullRepo($this->repos, $dir);

        // Control: plain git prints the address with its query string.
        $control = $this->repos->plainGit($dir, ['fetch', '--no-write-fetch-head', 'origin']);
        $this->assertNotSame(0, $control->getExitCode());
        $this->assertStringContainsString(self::QUERY_SECRET, $control->getErrorOutput(), 'premise: git\'s own text carries the query string');
        $this->assertStringContainsString('503', $control->getErrorOutput(), 'premise: the remote answered 503');
        $before = PullSnapshot::take($dir);

        $this->pullQueuedThenWorked();

        $pull = $this->pullColumns($id);
        $this->assertSame('fetch_failed', $pull['pull_result']);
        $fixed = substr(self::pullSentence('fetch_failed'), 0, -strlen('{git}'));
        $this->assertStringStartsWith($fixed.'fatal: ', $pull['pull_message'], 'the fixed part, then git\'s fatal line');
        $this->assertStringContainsString('503', $pull['pull_message']);
        $this->assertSame(1, (int) $pull['pull_failures']);
        PullSnapshot::assertUnchanged($before);
        $this->assertNothingSecret($id, $credential);
    }

    #[Test]
    #[DataProvider('credentials')]
    public function a_merge_git_refuses_is_update_failed_with_gits_line(string $credential): void
    {
        $bare = $this->repos->bareRemote();
        $dir = $this->repos->clone($bare);
        $pusher = $this->repos->pusher($bare);
        $this->repos->pushCommits($pusher, 1, ['README.md' => "pushed\n"]);
        $remote = $this->stand(HttpStandIn::smartHttp($bare));
        $this->repos->remoteAddress($dir, self::withCredential($remote->url(), $credential));
        $id = $this->addPullRepo($this->repos, $dir);
        $from = $this->repos->head($dir);
        $this->repos->actOn($dir, 'merge', 'write', 'README.md', "mine, written as the merge starts\n");

        $at = $this->pullQueuedThenWorked();

        $this->assertTrue($this->repos->actedOn($dir), 'premise: the user wrote the file as the merge started');
        $pull = $this->pullColumns($id);
        $this->assertSame('update_failed', $pull['pull_result']);
        $fixed = substr(self::pullSentence('update_failed'), 0, -strlen('{git}'));
        $this->assertStringStartsWith($fixed.'error: ', $pull['pull_message'], 'the fixed part, then git\'s error line');
        $this->assertStringContainsString('would be overwritten by merge', $pull['pull_message']);
        $this->assertSame(0, (int) $pull['pull_failures'], 'an update git refused does not back off');
        $this->assertSame($at->copy()->addMinutes(60)->toDateTimeString(), Carbon::parse($pull['pull_next_at'])->toDateTimeString());
        $this->assertSame($from, $this->repos->head($dir), 'the branch did not move');
        $this->assertSame("mine, written as the merge starts\n", file_get_contents($dir.'/README.md'), 'the user\'s bytes are kept');
        $this->assertNull($pull['pull_interrupted_at']);
        $this->assertNothingSecret($id, $credential);
    }

    // ------------------------------------------------------------------

    /**
     * The first pull of the added project: queued by the sweep, the
     * queued job checked for secrets, then worked. Returns its time.
     */
    private function pullQueuedThenWorked(): Carbon
    {
        $at = $this->queueFirstPull();
        $this->assertNoSecretIn(json_encode($this->queuedJobPayloads()), 'the queued job');
        $this->workUntilEmpty();
        $this->assertNoFailedJobs();

        return $at;
    }

    private function assertNothingSecret(string $projectId, string $credential): void
    {
        $pull = $this->pullColumns($projectId);
        $message = (string) $pull['pull_message'];
        $this->assertLessThanOrEqual(255, mb_strlen($message), 'the message fits its column');
        $this->assertNoSecretIn($message, 'the stored message');
        $this->assertStringNotContainsString('?', $message, 'no query string in the stored message');
        $this->assertNoSecretIn(json_encode($pull), 'the pull columns');
        $shown = $this->shownProject($projectId);
        $this->assertNoSecretIn(json_encode($shown), 'the Project resource');
        $this->assertArrayHasKey('pull', $shown, 'the Project resource has a pull key');
        $this->assertSame($pull['pull_result'], $shown['pull']['result']['code'] ?? null, 'the resource shows the stored result');
        $this->assertSame($message, $shown['pull']['result']['message'], 'the resource shows the stored message');
        $this->assertNoSecretIn($shown['pull']['result']['message'], 'the resource\'s pull.result.message');
        $this->assertNoSecretIn((string) $shown['pull']['state_message'], 'the resource\'s pull.state_message');
        foreach ($this->logged as $line) {
            $this->assertNoSecretIn($line, 'a log line');
        }
        $this->assertNotSame('', $credential);
    }

    private function assertNoSecretIn(string $text, string $where): void
    {
        foreach (['s3cr3t', 'ghp_', 'user:', self::QUERY_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $text, "{$where} carries no secret");
        }
    }

    /** $url (`http://host:port/path`) with $credential as its userinfo. */
    private static function withCredential(string $url, string $credential): string
    {
        return (string) preg_replace('#^http://#', 'http://'.$credential.'@', $url);
    }

    /** The first `fatal:` line of $text. */
    private static function firstFatal(string $text): string
    {
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if (str_starts_with($line, 'fatal: ')) {
                return $line;
            }
        }
        self::fail("no fatal line in: {$text}");
    }

    /** The id of a commit that exists only in a throwaway repository. */
    private function objectTheRemoteLacks(): string
    {
        $elsewhere = $this->repos->builder()->repo('elsewhere');
        $this->repos->builder()->commit($elsewhere, 'Only here', ['only-here.txt' => "only here\n"]);

        return $this->repos->head($elsewhere);
    }

    private function stand(HttpStandIn $standIn): HttpStandIn
    {
        $this->standIns[] = $standIn;

        return $standIn;
    }
}
