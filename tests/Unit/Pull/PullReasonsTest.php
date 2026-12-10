<?php

namespace Tests\Unit\Pull;

use ClarionApp\ProjectPortfolio\Pull\PullReasons;
use ClarionApp\ProjectPortfolio\Scan\CheckErrors;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every pull result code: its exact fixed sentence, its
 * group, whether it backs off and whether it is a setup reason. The
 * values filled in (`{n}`, `{m}`, `{names}`, `{op}`, `{git}`) never push a
 * message past 255 characters, and no sentence names a path, a node, a
 * user or an address.
 */
class PullReasonsTest extends TestCase
{
    /**
     * code => [group, backs off, setup, sentence with the values of fills()].
     * The four path-gate codes are checked against the scan's own
     * sentences separately (PATH_GATE).
     */
    private const TABLE = [
        'pulled'                => ['pulled', false, false, 'Pulled 3 commit(s) from its upstream.'],
        'up_to_date'            => ['up_to_date', false, false, 'Up to date with its upstream.'],
        'ahead'                 => ['ahead', false, false, 'Ahead of its upstream by 2 (local commits not pushed). Nothing to pull.'],
        'diverged'              => ['diverged', false, false, 'Diverged from its upstream: behind 3, ahead 2. It needs you: Clarion only fast-forwards.'],
        'uncommitted_in_way'    => ['refused', false, false, 'Not pulled: uncommitted changes to files the update would change are in the way: README.md.'],
        'local_file_in_way'     => ['refused', false, false, 'Not pulled: a local file that is not committed is in the way of a file the update would create: README.md.'],
        'filtered_files'        => ['refused', false, false, 'Not pulled: the update changes files that use a content filter (such as Git LFS), and Clarion does not run filters.'],
        'no_upstream'           => ['refused', false, false, 'Not pulled: no upstream branch is set for the current branch.'],
        'no_remote'             => ['refused', false, false, 'Not pulled: this repository has no remote.'],
        'detached'              => ['refused', false, false, 'Not pulled: the head is detached, so there is no branch to update.'],
        'unborn'                => ['refused', false, false, 'Not pulled: the branch has no commits yet.'],
        'operation_in_progress' => ['refused', false, false, 'Not pulled: a rebase is in progress in this repository.'],
        'upstream_gone'         => ['refused', false, false, 'Not pulled: the upstream branch no longer exists on the remote.'],
        'shallow'               => ['refused', false, false, 'Not pulled: the shallow history does not reach the update, and Clarion does not fetch more history.'],
        'outside_allowed'       => ['refused', false, false, 'Not pulled: the project path lies outside the locations this node allows.'],
        'git_outside_allowed'   => ['refused', false, false, "Not pulled: this repository's data lies outside the allowed locations."],
        'relocated'             => ['refused', false, false, 'Not pulled: the project directory was moved or replaced by a link.'],
        'directory_missing'     => ['refused', false, false, 'Not pulled: the directory is missing.'],
        'unreadable'            => ['refused', false, true, "Not pulled: that directory cannot be read. The operating system account that runs Clarion's background work needs read access to it."],
        'not_writable'          => ['refused', false, true, "Not pulled: the account Clarion's background work runs as cannot write to this directory. A person must give that account write access on this node."],
        'other_owner'           => ['refused', false, true, "Not pulled: git refuses this repository because it belongs to another account. A person must resolve the ownership on this node; Clarion does not override git's check."],
        'unsupported_remote'    => ['refused', false, true, "Not pulled: the remote's address type is not supported. Clarion pulls over https, http, ssh, git, or from a path inside the allowed locations."],
        'unsafe_config'         => ['refused', false, true, "Not pulled: this repository's own git settings name a remote helper, a partial clone, a bundle address, or network or credential settings, which Clarion will not use. A person must remove them on this node."],
        'git_missing'           => ['refused', false, true, 'Not pulled: a program pulling needs (git, timeout, setsid or ssh) is not available on this node.'],
        'credentials_missing'   => ['failed', true, true, 'Not pulled: the remote asked for credentials, and the background account has none it can use without a prompt. A person must set up non-interactive git credentials for that account.'],
        'credentials_refused'   => ['failed', true, true, "Not pulled: the remote refused the background account's credentials. A person must set up working non-interactive credentials for that account."],
        'ssh_key_refused'       => ['failed', true, true, "Not pulled: the remote refused the background account's ssh key. A person must give that account a key the remote accepts that needs no passphrase prompt (for example one held by its ssh agent)."],
        'unknown_host_key'      => ['failed', true, true, "Not pulled: the remote's host key is not known to the background account. A person must add it to that account's known hosts; Clarion never accepts one itself."],
        'unreachable'           => ['failed', true, false, 'Not pulled: the remote could not be reached.'],
        'remote_timeout'        => ['failed', true, false, 'Not pulled: the remote did not answer in time.'],
        'remote_not_found'      => ['failed', true, false, 'Not pulled: the remote repository was not found, or the background account may not read it.'],
        'fetch_failed'          => ['failed', true, false, 'Not pulled: the fetch failed: fatal: the remote end hung up'],
        'update_failed'         => ['failed', false, false, 'Not pulled: git could not fast-forward the branch, and nothing was changed: fatal: the remote end hung up'],
        'pull_failed'           => ['failed', false, false, 'Not pulled: the pull could not be completed. Nothing was changed.'],
        'busy'                  => ['stopped', false, false, 'Not pulled: another git program was working on this repository. Clarion tries again at the next interval.'],
        'changed_meanwhile'     => ['stopped', false, false, 'Not pulled: the branch changed while Clarion was checking it. It tries again at the next interval.'],
        'stopped'               => ['stopped', false, false, 'Not pulled: pulling was switched off, or the project paused, moved or removed, before the update.'],
        'interrupted'           => ['interrupted', false, false, 'The last pull was interrupted while it updated the branch or files. The repository may need your attention; Clarion will not pull it until it is consistent again.'],
    ];

    /** Pull code => the scan's `CheckErrors` code whose sentence follows "Not pulled: ". */
    private const PATH_GATE = [
        'outside_allowed'     => 'outside_allowed',
        'git_outside_allowed' => 'git_outside_allowed',
        'relocated'           => 'relocated',
        'unreadable'          => 'unreadable',
    ];

    private const GROUPS = ['pulled', 'up_to_date', 'ahead', 'diverged', 'refused', 'failed', 'stopped', 'interrupted'];

    private const OPS = ['merge', 'rebase', 'cherry-pick', 'revert', 'bisect'];

    /** The values every sentence in TABLE is written with. */
    private static function fills(): array
    {
        return ['n' => 3, 'm' => 2, 'names' => ['README.md'], 'op' => 'rebase', 'git' => 'fatal: the remote end hung up'];
    }

    #[Test]
    public function the_codes_are_exactly_the_api_codes(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(self::TABLE), PullReasons::codes());
    }

    /** @return array<string, array{0: string}> */
    public static function codes(): array
    {
        return array_combine(array_keys(self::TABLE), array_map(static fn (string $c): array => [$c], array_keys(self::TABLE)));
    }

    #[DataProvider('codes')]
    #[Test]
    public function each_sentence_group_and_flag_is_the_api_one(string $code): void
    {
        [$group, $backsOff, $setup, $sentence] = self::TABLE[$code];

        $this->assertSame($sentence, PullReasons::message($code, self::fills()), "{$code}: sentence");
        $this->assertSame($group, PullReasons::group($code), "{$code}: group");
        $this->assertContains(PullReasons::group($code), self::GROUPS, "{$code}: exactly one of the groups");
        $this->assertSame($backsOff, PullReasons::backsOff($code), "{$code}: back-off");
        $this->assertSame($setup, PullReasons::isSetup($code), "{$code}: setup");
    }

    #[Test]
    public function the_path_gate_sentences_are_the_scan_sentences_after_not_pulled(): void
    {
        foreach (self::PATH_GATE as $code => $scanCode) {
            $this->assertTrue(CheckErrors::known($scanCode), "premise: the scan has a sentence for {$scanCode}");
            $this->assertSame(
                'Not pulled: '.lcfirst(CheckErrors::sentence($scanCode)),
                PullReasons::message($code),
                "{$code}: \"Not pulled: \" followed by the scan's own sentence"
            );
        }
    }

    #[Test]
    public function each_operation_in_progress_is_named(): void
    {
        foreach (self::OPS as $op) {
            $this->assertSame(
                "Not pulled: a {$op} is in progress in this repository.",
                PullReasons::message('operation_in_progress', ['op' => $op]),
            );
        }
    }

    #[Test]
    public function an_operation_outside_the_five_is_never_written_into_the_sentence(): void
    {
        $message = PullReasons::message('operation_in_progress', ['op' => '/home/someone/evil']);

        $this->assertStringStartsWith('Not pulled: a', $message, 'still the operation sentence');
        $this->assertStringNotContainsString('evil', $message);
        $this->assertStringNotContainsString('/', $message);
    }

    #[Test]
    public function at_most_five_names_are_shown_and_the_rest_are_counted(): void
    {
        $names = ['a.txt', 'b.txt', 'c.txt', 'd.txt', 'e.txt', 'f.txt', 'g.txt'];

        $this->assertSame(
            'Not pulled: uncommitted changes to files the update would change are in the way: a.txt, b.txt, c.txt, d.txt, e.txt and 2 more.',
            PullReasons::message('uncommitted_in_way', ['names' => $names]),
        );
        $this->assertSame(
            'Not pulled: a local file that is not committed is in the way of a file the update would create: a.txt, b.txt.',
            PullReasons::message('local_file_in_way', ['names' => ['a.txt', 'b.txt']]),
        );
    }

    #[Test]
    public function secret_names_are_only_counted(): void
    {
        $message = PullReasons::message('uncommitted_in_way', ['names' => ['a.txt', '.env', 'config/server.pem', 'id_rsa', 'b.txt']]);

        $this->assertSame(
            'Not pulled: uncommitted changes to files the update would change are in the way: a.txt, b.txt and 3 more.',
            $message,
        );
        foreach (['.env', 'server.pem', 'id_rsa'] as $secret) {
            $this->assertStringNotContainsString($secret, $message);
        }
    }

    #[Test]
    public function each_name_is_cut_to_60_characters(): void
    {
        $long = str_repeat("\u{1F600}", 80);

        $message = PullReasons::message('uncommitted_in_way', ['names' => [$long]]);

        $this->assertStringContainsString(str_repeat("\u{1F600}", 60), $message);
        $this->assertStringNotContainsString(str_repeat("\u{1F600}", 61), $message);
        $this->assertTrue(mb_check_encoding($message, 'UTF-8'));
    }

    #[Test]
    public function the_largest_values_keep_every_message_within_255_characters(): void
    {
        $largest = [
            'n'     => PHP_INT_MAX,
            'm'     => PHP_INT_MAX,
            'names' => array_map(static fn (int $i): string => str_repeat("\u{1F600}", 59).$i, range(1, 12)),
            'op'    => 'cherry-pick',
            'git'   => str_repeat("\u{1F600}", 200),
        ];

        foreach (PullReasons::codes() as $code) {
            $message = PullReasons::message($code, $largest);

            $this->assertNotSame('', $message, "{$code}: a message");
            $this->assertLessThanOrEqual(255, mb_strlen($message, 'UTF-8'), "{$code}: at most 255 characters");
            $this->assertTrue(mb_check_encoding($message, 'UTF-8'), "{$code}: no character split");
            $this->assertSame(TextCut::line($message, 255), $message, "{$code}: already one line of at most 255");
        }
    }

    #[Test]
    public function the_git_text_is_kept_up_to_its_200_characters_where_room_allows(): void
    {
        $git = 'fatal: '.str_repeat('x', 193);

        $this->assertSame('Not pulled: the fetch failed: '.$git, PullReasons::message('fetch_failed', ['git' => $git]));
    }

    #[Test]
    public function every_fixed_sentence_is_at_most_220_characters(): void
    {
        $plain = ['n' => 1, 'm' => 1, 'names' => ['a'], 'op' => 'cherry-pick', 'git' => ''];

        foreach (PullReasons::codes() as $code) {
            $message = PullReasons::message($code, $plain);
            $this->assertNotSame('', $message, "{$code}: a sentence");
            $this->assertLessThanOrEqual(220, mb_strlen($message, 'UTF-8'), "{$code}: the fixed part is at most 220 characters");
        }
    }

    #[Test]
    public function no_sentence_names_a_path_a_node_a_user_or_an_address(): void
    {
        $nodeId = (string) config('clarion.node_id');
        $this->assertNotSame('', $nodeId, 'premise: this node has an id');
        $values = ['n' => 1, 'm' => 1, 'names' => ['a'], 'op' => 'merge', 'git' => 'fatal: x'];

        foreach (PullReasons::codes() as $code) {
            $message = PullReasons::message($code, $values);
            $this->assertNotSame('', $message, "{$code}: a sentence");
            $this->assertStringNotContainsString('/', $message, "{$code}: no path");
            $this->assertStringNotContainsString('@', $message, "{$code}: no user or address");
            $this->assertStringNotContainsString('://', $message, "{$code}: no address");
            $this->assertStringNotContainsString($nodeId, $message, "{$code}: no node id");
        }
    }
}
