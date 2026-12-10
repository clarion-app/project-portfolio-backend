<?php

namespace Tests\Support;

use PHPUnit\Framework\Assert;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A real OpenSSH server for the pull tests: `/usr/sbin/sshd -D -e` run
 * unprivileged, as the test's own account, on a free 127.0.0.1 port, with a
 * generated ed25519 host key and its own authorized keys. git reaches a bare
 * repository through it with the real `ssh` and `git-upload-pack`.
 *
 * The client side is a generated wrapper script, `exec <ssh> -F <config>
 * "$@"`, whose config sets the known-hosts file, the identity file,
 * `IdentitiesOnly yes` and `IdentityAgent none`, so the developer's own
 * keys, agent and known hosts are never used. It only adds account-level
 * configuration, what a person writes in `~/.ssh/config`; the caller's own
 * `-o` options still apply and win.
 *
 * Keys: a good key (no passphrase, authorized), a passphrase key
 * (authorized, but it needs a prompt) and none. The host starts unknown.
 *
 * Skips the test with a message naming /usr/sbin/sshd when it is absent.
 */
final class SshServer
{
    public const SSHD = '/usr/sbin/sshd';

    public const PASSPHRASE = 'stand-in passphrase';

    private string $dir;

    private int $port = 0;

    private ?StandInProcess $process = null;

    private function __construct()
    {
        $this->dir = sys_get_temp_dir().'/pp-sshd-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    public static function start(): self
    {
        if (!is_file(self::SSHD) || !is_executable(self::SSHD)) {
            Assert::markTestSkipped('needs '.self::SSHD.' (the OpenSSH server) to run a real ssh remote; it is absent on this machine');
        }

        $server = new self();
        $server->boot();

        return $server;
    }

    /** The account the server lets in (the test's own). */
    public function user(): string
    {
        return (string) (posix_getpwuid(posix_geteuid())['name'] ?? '');
    }

    public function port(): int
    {
        return $this->port;
    }

    /** `ssh://<user>@127.0.0.1:<port><absolute path>` for a bare repository. */
    public function url(string $bareRepo): string
    {
        return 'ssh://'.$this->user().'@127.0.0.1:'.$this->port.$bareRepo;
    }

    /** The generated ssh wrapper (set it as `project-portfolio.ssh_binary`). */
    public function wrapper(): string
    {
        return $this->dir.'/ssh-wrapper';
    }

    /** Record the server's host key in the client's known-hosts file. */
    public function knowHost(): void
    {
        $pub = preg_split('/\s+/', trim((string) file_get_contents($this->dir.'/host_ed25519.pub'))) ?: [];
        file_put_contents($this->dir.'/known_hosts', '[127.0.0.1]:'.$this->port.' '.$pub[0].' '.$pub[1]."\n");
    }

    /** The client's known-hosts file (the only one the wrapper's ssh reads). */
    public function knownHosts(): string
    {
        return $this->dir.'/known_hosts';
    }

    /** Empty the client's known-hosts file (the host is unknown again). */
    public function forgetHost(): void
    {
        file_put_contents($this->dir.'/known_hosts', '');
    }

    /** The key the wrapper offers: 'good', 'passphrase' or 'none'. */
    public function useKey(string $key): void
    {
        $file = match ($key) {
            'good'       => $this->dir.'/client_good',
            'passphrase' => $this->dir.'/client_passphrase',
            'none'       => $this->dir.'/client_absent',
            default      => throw new RuntimeException("unknown key {$key}"),
        };
        $this->writeClientConfig($file);
    }

    public function pid(): ?int
    {
        return $this->process?->pid();
    }

    /** The server's own log (sshd -e). */
    public function log(): string
    {
        return (string) @file_get_contents($this->dir.'/sshd.out');
    }

    public function stop(): void
    {
        $this->process?->stop();
        $this->process = null;
        if (is_dir($this->dir)) {
            (new Process(['rm', '-rf', $this->dir]))->run();
        }
    }

    private function boot(): void
    {
        $this->keygen('host_ed25519', '');
        $this->keygen('client_good', '');
        $this->keygen('client_passphrase', self::PASSPHRASE);
        file_put_contents(
            $this->dir.'/authorized_keys',
            file_get_contents($this->dir.'/client_good.pub').file_get_contents($this->dir.'/client_passphrase.pub'),
        );
        chmod($this->dir.'/authorized_keys', 0600);
        $this->forgetHost();

        $ssh = trim((string) shell_exec('command -v ssh'));
        if ($ssh === '') {
            throw new RuntimeException('the ssh client is not installed');
        }
        file_put_contents($this->wrapper(), "#!/bin/sh\nexec ".escapeshellarg($ssh).' -F '.escapeshellarg($this->dir.'/ssh_config')." \"\$@\"\n");
        chmod($this->wrapper(), 0700);
        $this->useKey('good');

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->port = StandInProcess::freePort();
            file_put_contents($this->dir.'/sshd_config', implode("\n", [
                'Port '.$this->port,
                'ListenAddress 127.0.0.1',
                'HostKey '.$this->dir.'/host_ed25519',
                'PidFile '.$this->dir.'/sshd.pid',
                'AuthorizedKeysFile '.$this->dir.'/authorized_keys',
                'StrictModes no',
                'UsePAM no',
                'PubkeyAuthentication yes',
                'PasswordAuthentication no',
                'KbdInteractiveAuthentication no',
                'PermitUserEnvironment no',
                'AllowTcpForwarding no',
                'AllowAgentForwarding no',
                'X11Forwarding no',
                'PrintMotd no',
                'PerSourcePenalties no',
                'MaxStartups 100',
                'MaxAuthTries 10',
                '',
            ]));
            $this->process = StandInProcess::start(
                [self::SSHD, '-D', '-e', '-f', $this->dir.'/sshd_config'],
                $this->dir,
                $this->dir.'/sshd.out',
            );
            if ($this->process->waitUntilListening($this->port)) {
                $server = $this;
                register_shutdown_function(static function () use ($server): void {
                    $server->stop();
                });

                return;
            }
            $this->process->stop();
        }

        throw new RuntimeException('sshd did not start: '.$this->log());
    }

    private function writeClientConfig(string $identityFile): void
    {
        file_put_contents($this->dir.'/ssh_config', implode("\n", [
            'Host *',
            '  UserKnownHostsFile '.$this->dir.'/known_hosts',
            '  GlobalKnownHostsFile /dev/null',
            '  IdentityFile '.$identityFile,
            '  IdentitiesOnly yes',
            '  IdentityAgent none',
            '',
        ]));
    }

    private function keygen(string $name, string $passphrase): void
    {
        $process = new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', $passphrase, '-C', 'pp-stand-in', '-f', $this->dir.'/'.$name]);
        $process->mustRun();
    }
}
