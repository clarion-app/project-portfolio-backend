<?php

namespace ClarionApp\ProjectPortfolio\Pull;

use ClarionApp\ProjectPortfolio\Scan\CheckErrors;
use ClarionApp\ProjectPortfolio\Scan\SecretPatterns;
use ClarionApp\ProjectPortfolio\Support\TextCut;

/**
 * The pull's result codes: each one's fixed sentence, its group (what the
 * Project screen shows), whether it counts towards the back-off and
 * whether it is a setup reason (something a person must fix on the node).
 *
 * Values filled into a sentence: `{n}` and `{m}` (counts), `{names}` (at
 * most five file names that match no secret pattern, each cut to 60
 * characters, then " and N more"), `{op}` (one of five operations) and
 * `{git}` (git's own text, already sanitised, cut to 200). The message is
 * always one line of at most 255 characters. No sentence names a path, a
 * node, a user or an address.
 */
final class PullReasons
{
    public const MESSAGE_MAX = 255;

    private const NAMES_SHOWN = 5;

    private const NAME_MAX = 60;

    private const OPERATIONS = ['merge', 'rebase', 'cherry-pick', 'revert', 'bisect'];

    /** The operation named when the one given is not one of the five. */
    private const UNKNOWN_OPERATION = 'git operation';

    private const PREFIX = 'Not pulled: ';

    /** Codes whose sentence is the scan's own sentence after "Not pulled: ". */
    private const SCAN_SENTENCES = [
        'outside_allowed'     => 'outside_allowed',
        'git_outside_allowed' => 'git_outside_allowed',
        'relocated'           => 'relocated',
        'unreadable'          => 'unreadable',
    ];

    /** code => [group, backs off, setup, sentence (null: the scan's own)]. */
    private const TABLE = [
        'pulled'                => ['pulled', false, false, 'Pulled {n} commit(s) from its upstream.'],
        'up_to_date'            => ['up_to_date', false, false, 'Up to date with its upstream.'],
        'ahead'                 => ['ahead', false, false, 'Ahead of its upstream by {m} (local commits not pushed). Nothing to pull.'],
        'diverged'              => ['diverged', false, false, 'Diverged from its upstream: behind {n}, ahead {m}. It needs you: Clarion only fast-forwards.'],
        'uncommitted_in_way'    => ['refused', false, false, 'Not pulled: uncommitted changes to files the update would change are in the way: {names}.'],
        'local_file_in_way'     => ['refused', false, false, 'Not pulled: a local file that is not committed is in the way of a file the update would create: {names}.'],
        'filtered_files'        => ['refused', false, false, 'Not pulled: the update changes files that use a content filter (such as Git LFS), and Clarion does not run filters.'],
        'no_upstream'           => ['refused', false, false, 'Not pulled: no upstream branch is set for the current branch.'],
        'no_remote'             => ['refused', false, false, 'Not pulled: this repository has no remote.'],
        'detached'              => ['refused', false, false, 'Not pulled: the head is detached, so there is no branch to update.'],
        'unborn'                => ['refused', false, false, 'Not pulled: the branch has no commits yet.'],
        'operation_in_progress' => ['refused', false, false, 'Not pulled: a {op} is in progress in this repository.'],
        'upstream_gone'         => ['refused', false, false, 'Not pulled: the upstream branch no longer exists on the remote.'],
        'shallow'               => ['refused', false, false, 'Not pulled: the shallow history does not reach the update, and Clarion does not fetch more history.'],
        'outside_allowed'       => ['refused', false, false, null],
        'git_outside_allowed'   => ['refused', false, false, null],
        'relocated'             => ['refused', false, false, null],
        'directory_missing'     => ['refused', false, false, 'Not pulled: the directory is missing.'],
        'unreadable'            => ['refused', false, true, null],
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
        'fetch_failed'          => ['failed', true, false, 'Not pulled: the fetch failed: {git}'],
        'update_failed'         => ['failed', false, false, 'Not pulled: git could not fast-forward the branch, and nothing was changed: {git}'],
        'pull_failed'           => ['failed', false, false, 'Not pulled: the pull could not be completed. Nothing was changed.'],
        'busy'                  => ['stopped', false, false, 'Not pulled: another git program was working on this repository. Clarion tries again at the next interval.'],
        'changed_meanwhile'     => ['stopped', false, false, 'Not pulled: the branch changed while Clarion was checking it. It tries again at the next interval.'],
        'stopped'               => ['stopped', false, false, 'Not pulled: pulling was switched off, or the project paused, moved or removed, before the update.'],
        'interrupted'           => ['interrupted', false, false, 'The last pull was interrupted while it updated the branch or files. The repository may need your attention; Clarion will not pull it until it is consistent again.'],
    ];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::TABLE);
    }

    public static function known(string $code): bool
    {
        return isset(self::TABLE[$code]);
    }

    /**
     * The stored message of $code with its values filled in: `n`, `m`
     * (counts), `names` (list of file names), `op` (the operation in
     * progress), `git` (git's own text, already sanitised). One line of at
     * most 255 characters.
     *
     * @param array{n?: int, m?: int, names?: list<string>, op?: string, git?: string} $values
     */
    public static function message(string $code, array $values = []): string
    {
        $sentence = self::sentence($code);

        $message = strtr($sentence, [
            '{n}'     => (string) (int) ($values['n'] ?? 0),
            '{m}'     => (string) (int) ($values['m'] ?? 0),
            '{names}' => self::names($values['names'] ?? []),
            '{op}'    => self::operation($values['op'] ?? null),
            '{git}'   => (string) TextCut::line((string) ($values['git'] ?? ''), GitText::MAX_CHARACTERS),
        ]);

        return rtrim((string) TextCut::line($message, self::MESSAGE_MAX));
    }

    public static function group(string $code): string
    {
        return self::row($code)[0];
    }

    public static function backsOff(string $code): bool
    {
        return self::row($code)[1];
    }

    public static function isSetup(string $code): bool
    {
        return self::row($code)[2];
    }

    // ------------------------------------------------------------------

    private static function sentence(string $code): string
    {
        $sentence = self::row($code)[3];
        if ($sentence !== null) {
            return $sentence;
        }

        return self::PREFIX.lcfirst(CheckErrors::sentence(self::SCAN_SENTENCES[$code]));
    }

    /** @return array{0: string, 1: bool, 2: bool, 3: string|null} */
    private static function row(string $code): array
    {
        return self::TABLE[$code] ?? self::TABLE['pull_failed'];
    }

    private static function operation(mixed $op): string
    {
        return is_string($op) && in_array($op, self::OPERATIONS, true) ? $op : self::UNKNOWN_OPERATION;
    }

    /**
     * At most five names that match no secret pattern, each cut to 60
     * characters, joined by ", ", then " and N more" for the rest (secret
     * names are only counted).
     *
     * @param mixed $names
     */
    private static function names(mixed $names): string
    {
        $names = is_array($names) ? array_values($names) : [];

        $shown = [];
        $hidden = 0;
        foreach ($names as $name) {
            $secret = ! is_string($name) || SecretPatterns::matches($name);
            $name = is_string($name) ? (string) TextCut::line($name, self::NAME_MAX) : '';
            if ($secret || $name === '' || count($shown) >= self::NAMES_SHOWN) {
                $hidden++;
                continue;
            }
            $shown[] = $name;
        }

        if ($shown === []) {
            return $hidden === 1 ? '1 file' : "{$hidden} files";
        }

        $text = implode(', ', $shown);

        return $hidden > 0 ? "{$text} and {$hidden} more" : $text;
    }
}
