<?php

namespace ClarionApp\ProjectPortfolio\Git;

use ClarionApp\ProjectPortfolio\Pull\PullSettings;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * The only place a network-capable git process is started.
 *
 * Every process is one allowlisted `PullCommand` shape (anything else is
 * refused before a process starts), started in the project directory as
 *
 *   setsid --wait timeout --kill-after=5 <s> git --no-pager --git-dir=<g>
 *     --work-tree=<p> -c … <filter overrides> <subcommand> <args>
 *
 * - `setsid` (outermost) gives the process no controlling terminal, so
 *   neither git nor ssh can open `/dev/tty` and prompt; `timeout` signals
 *   git's whole process group, so `git-remote-http`, `ssh` and
 *   `git-upload-pack` stop with it. Symfony's own timeout is `<s> + 8`,
 *   after `timeout`'s KILL at `<s> + 5`, so it never races it.
 * - `<s>` is the shape's own limit (the fetch, the update, or the local
 *   read limit), never more than the time left before the deadline; with
 *   less than a second left the process is not started.
 * - The `-c` values neutralise every program-naming or transport setting
 *   a repository can carry that an override can beat; no
 *   `credential.*`, no `safe.directory` (git's ownership check stands)
 *   and no `protocol.allow=never` (the pull uses the network).
 * - The environment is replaced: nothing of the worker's own reaches git
 *   but its absolute PATH entries, its proxy variables and (when the node
 *   allows it) its ssh agent socket. The account's credential helpers
 *   travel only as `GIT_CONFIG_COUNT` pairs, after an empty
 *   `credential.helper` that clears every helper the repository names, so
 *   no helper value is ever in a process's arguments.
 * - Standard input is empty (the attribute check alone feeds its paths).
 */
final class PullRunner
{
    /** `timeout` sends KILL this many seconds after its TERM. */
    public const KILL_AFTER_SECONDS = 5;

    /** Symfony's backstop fires this many seconds after the shape's limit. */
    public const BACKSTOP_SECONDS = 8;

    /** Exit codes of `timeout` when the limit was reached (TERM, then KILL). */
    private const TIMED_OUT_EXITS = [124, 137];

    /** The overrides every pull process carries. */
    private const COMMON_OVERRIDES = [
        'core.hooksPath=/dev/null',
        'core.fsmonitor=false',
        'core.alternateRefsCommand=',
        'core.sshCommand=',
        'core.askPass=',
        'transfer.bundleURI=false',
        'http.sslVerify=true',
        'merge.verifySignatures=false',
        'merge.autoStash=false',
        'diff.external=',
        'gc.auto=0',
        'maintenance.auto=false',
        'submodule.recurse=false',
        'fetch.recurseSubmodules=false',
    ];

    /** The ssh options of every pull: never interactive, never accept a host key, no forwarding. */
    public const SSH_OPTIONS = [
        '-o', 'BatchMode=yes',
        '-o', 'StrictHostKeyChecking=yes',
        '-o', 'UpdateHostKeys=no',
        '-o', 'PasswordAuthentication=no',
        '-o', 'KbdInteractiveAuthentication=no',
        '-o', 'ConnectTimeout=15',
        '-o', 'ServerAliveInterval=15',
        '-o', 'ServerAliveCountMax=2',
        '-o', 'ClearAllForwardings=yes',
        '-o', 'PermitLocalCommand=no',
        '-o', 'RequestTTY=no',
    ];

    /** The worker's proxy variables, passed through (the account's own choice). */
    private const PROXY_VARIABLES = ['http_proxy', 'https_proxy', 'HTTPS_PROXY', 'no_proxy', 'NO_PROXY', 'all_proxy', 'ALL_PROXY'];

    /** Driver names outside this set are refused rather than passed on. */
    private const DRIVER_NAME_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    /** The end of the time this runner's processes may use (seconds since the epoch), or none. */
    private ?float $deadline;

    private string $home;

    /** @var list<array{0: string, 1: string}> */
    private array $helpers;

    /** @var array<string, list<string>> the filter overrides, per project path */
    private array $filterOverrides = [];

    /**
     * @param list<array{0: string, 1: string}>|null $helpers the account's helper pairs (read from its home when null)
     * @param string|null                            $home    the account home (`PullSettings::home()` when null)
     */
    public function __construct(?float $deadline = null, ?array $helpers = null, ?string $home = null)
    {
        $this->deadline = $deadline;
        $this->home = $home ?? PullSettings::home();
        $this->helpers = $helpers ?? AccountCredentials::helpers($this->home);
    }

    /**
     * Run an allowlisted pull command in $path. A non-zero exit is
     * returned, not thrown; `timed_out` is true when `timeout` (or the
     * backstop) stopped the process.
     *
     * Throws `GitFailure::unsafeCommand()` for a shape no named constructor
     * built, `GitFailure::missing()` when a program cannot be found or
     * started, and `GitFailure::timeout()` when less than a second is left
     * before the deadline (nothing is started).
     *
     * @param list<string> $filterOverrides from filterOverrides()
     * @return array{exit: int, output: string, error: string, timed_out: bool}
     */
    public function run(PullCommand $command, string $path, ?GitRepository $repo, array $filterOverrides = []): array
    {
        $process = $this->processFor($command, $path, $repo, $filterOverrides);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['exit' => 124, 'output' => $process->getOutput(), 'error' => $process->getErrorOutput(), 'timed_out' => true];
        } catch (ProcessSignaledException) {
            return ['exit' => 128 + (int) $process->getTermSignal(), 'output' => $process->getOutput(), 'error' => $process->getErrorOutput(), 'timed_out' => false];
        } catch (ProcessStartFailedException) {
            throw GitFailure::missing();
        }

        $exit = (int) $process->getExitCode();

        return [
            'exit'      => $exit,
            'output'    => $process->getOutput(),
            'error'     => $process->getErrorOutput(),
            'timed_out' => in_array($exit, self::TIMED_OUT_EXITS, true),
        ];
    }

    /** The process run() starts for $command (not started). Refuses a non-allowlisted shape. */
    public function processFor(PullCommand $command, string $path, ?GitRepository $repo, array $filterOverrides = []): Process
    {
        if (! $command->isAllowlisted()) {
            throw GitFailure::unsafeCommand();
        }
        if ($command->needsRepository() && $repo === null) {
            throw GitFailure::unsafeCommand();
        }

        $pathEnv = (string) getenv('PATH');
        $setsid = GitRunner::resolveBinary((string) config('project-portfolio.setsid_binary', 'setsid'), $pathEnv);
        $timeout = GitRunner::resolveBinary((string) config('project-portfolio.timeout_binary', 'timeout'), $pathEnv);
        $git = GitRunner::resolveBinary((string) config('project-portfolio.git_binary', 'git'), $pathEnv);
        if ($setsid === null || $timeout === null || $git === null) {
            throw GitFailure::missing();
        }

        $seconds = $this->secondsFor($command);

        $args = [$setsid, '--wait', $timeout, '--kill-after='.self::KILL_AFTER_SECONDS, self::formatSeconds($seconds), $git, '--no-pager'];
        if ($command->needsRepository()) {
            $args[] = '--git-dir='.$repo->gitDir;
            $args[] = '--work-tree='.$path;
        }
        $overrides = $command->carriesOverrides() ? array_merge(self::COMMON_OVERRIDES, $command->overrides()) : $command->overrides();
        foreach ($overrides as $override) {
            $args[] = '-c';
            $args[] = $override;
        }
        foreach ($filterOverrides as $override) {
            $args[] = $override;
        }
        $args[] = $command->subcommand();
        foreach ($command->args() as $arg) {
            $args[] = $arg;
        }

        return new Process(
            $args,
            $path,
            $this->environment($command, $path),
            $command->input(),
            $seconds + self::BACKSTOP_SECONDS,
        );
    }

    /**
     * The filter overrides for $path: for every filter driver name the
     * repository's configuration names, `-c filter.<n>.clean= -c
     * filter.<n>.smudge= -c filter.<n>.process= -c filter.<n>.required=false`
     * (git treats an empty command as no filter). Enumerated once per path.
     * A name outside the allowed characters is refused (`git_unsafe_config`).
     *
     * @return list<string>
     */
    public function filterOverrides(string $path, GitRepository $repo): array
    {
        if (isset($this->filterOverrides[$path])) {
            return $this->filterOverrides[$path];
        }

        $result = $this->run(PullCommand::filterDrivers(), $path, $repo);
        if ($result['exit'] !== 0 && $result['exit'] !== 1) {
            throw GitFailure::failed();
        }

        $names = [];
        foreach (explode("\n", $result['output']) as $line) {
            if (preg_match('/^filter\.(.+)\.(clean|smudge|process|required)$/i', trim($line), $m) === 1) {
                $names[$m[1]] = true;
            }
        }
        $names = array_keys($names);
        sort($names);

        $overrides = [];
        foreach ($names as $name) {
            if (preg_match(self::DRIVER_NAME_PATTERN, (string) $name) !== 1) {
                throw GitFailure::unsafeConfig();
            }
            foreach (['clean=', 'smudge=', 'process=', 'required=false'] as $setting) {
                $overrides[] = '-c';
                $overrides[] = 'filter.'.$name.'.'.$setting;
            }
        }

        return $this->filterOverrides[$path] = $overrides;
    }

    /** Whether the ssh program a pull would start can be found. */
    public static function sshAvailable(): bool
    {
        return self::sshBinary() !== null;
    }

    /** The worker's PATH, its absolute entries only (a relative entry could resolve inside the project). */
    public static function absolutePath(): string
    {
        return implode(PATH_SEPARATOR, array_values(array_filter(
            explode(PATH_SEPARATOR, (string) getenv('PATH')),
            static fn (string $dir): bool => str_starts_with($dir, '/'),
        )));
    }

    /**
     * Every variable name a Symfony Process would otherwise inherit from
     * the worker (it merges the worker's environment under the one it is
     * given; only a `false` value removes an inherited variable).
     *
     * @return list<string>
     */
    public static function inheritedNames(): array
    {
        $names = array_keys(getenv());
        foreach ([$_ENV, $_SERVER] as $source) {
            foreach ($source as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $names[] = $name;
                }
            }
        }

        return array_values(array_unique(array_map('strval', $names)));
    }

    // ------------------------------------------------------------------

    /** The shape's own limit, bounded by the time left before the deadline. */
    private function secondsFor(PullCommand $command): float
    {
        $own = (float) match ($command->kind()) {
            'fetch' => PullSettings::fetchSeconds(),
            'merge' => PullSettings::updateSeconds(),
            default => (int) config('project-portfolio.git_timeout_seconds', 10),
        };

        if ($this->deadline === null) {
            return $own;
        }

        $remaining = floor(($this->deadline - microtime(true)) * 1000) / 1000;
        if ($remaining < 1.0) {
            throw GitFailure::timeout();
        }

        return min($own, $remaining);
    }

    private static function formatSeconds(float $seconds): string
    {
        if ($seconds === floor($seconds)) {
            return (string) (int) $seconds;
        }

        return rtrim(rtrim(sprintf('%.3F', $seconds), '0'), '.');
    }

    /** The replaced environment of one pull process. */
    private function environment(PullCommand $command, string $path): array
    {
        $env = [];
        foreach (self::inheritedNames() as $name) {
            $env[$name] = false;
        }

        $ssh = self::sshBinary() ?? (string) config('project-portfolio.ssh_binary', 'ssh');

        $own = [
            'PATH'                     => self::absolutePath(),
            'HOME'                     => $this->home,
            'XDG_CONFIG_HOME'          => $this->home.'/.config',
            'GIT_CONFIG_GLOBAL'        => '/dev/null',
            'GIT_CONFIG_NOSYSTEM'      => '1',
            'GIT_TERMINAL_PROMPT'      => '0',
            'GIT_ASKPASS'              => '',
            'SSH_ASKPASS'              => '',
            'SSH_ASKPASS_REQUIRE'      => 'never',
            'GIT_PROXY_COMMAND'        => '',
            'GIT_ALLOW_PROTOCOL'       => 'https:http:ssh:git:file',
            'GIT_NO_LAZY_FETCH'        => '1',
            'GIT_NO_REPLACE_OBJECTS'   => '1',
            'GIT_SSH_VARIANT'          => 'ssh',
            'GIT_SSH_COMMAND'          => escapeshellarg($ssh).' '.implode(' ', self::SSH_OPTIONS),
            'GIT_PAGER'                => 'cat',
            'GIT_HTTP_LOW_SPEED_LIMIT' => '1000',
            'GIT_HTTP_LOW_SPEED_TIME'  => '20',
            'LC_ALL'                   => 'C',
        ];

        // The account's helpers, after an empty value that clears every
        // helper the repository names.
        $pairs = array_merge([['credential.helper', '']], $this->helpers);
        $own['GIT_CONFIG_COUNT'] = (string) count($pairs);
        foreach ($pairs as $i => [$key, $value]) {
            $own['GIT_CONFIG_KEY_'.$i] = $key;
            $own['GIT_CONFIG_VALUE_'.$i] = $value;
        }

        if (! $command->writes()) {
            $own['GIT_OPTIONAL_LOCKS'] = '0';
        }
        if (! $command->needsRepository()) {
            $own['GIT_CEILING_DIRECTORIES'] = dirname($path);
        }

        foreach (self::PROXY_VARIABLES as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $own[$name] = $value;
            }
        }

        $agent = $this->agentSocket();
        if ($agent !== null) {
            $own['SSH_AUTH_SOCK'] = $agent;
        }

        return array_merge($env, $own);
    }

    /** The ssh agent socket passed to ssh, or null (the node does not allow it, or there is none). */
    private function agentSocket(): ?string
    {
        if (! PullSettings::useSshAgent()) {
            return null;
        }

        $override = config('project-portfolio.pull_ssh_auth_sock_override');
        $socket = is_string($override) && $override !== '' ? $override : getenv('SSH_AUTH_SOCK');

        return is_string($socket) && $socket !== '' ? $socket : null;
    }

    private static function sshBinary(): ?string
    {
        return GitRunner::resolveBinary((string) config('project-portfolio.ssh_binary', 'ssh'), (string) getenv('PATH'));
    }
}
