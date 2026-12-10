<?php

namespace Tests\Unit\Pull;

use ClarionApp\ProjectPortfolio\Git\RemoteAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Which remote addresses a pull fetches from (after git's own rewrites):
 * https, http, ssh, git and scp-like addresses whose host does not start
 * with `-`, and a local path or `file://` address whose real path lies
 * inside the allowed roots. Anything else is unsupported: remote helpers
 * (`ext::`, `fd::`, `<helper>::`), other schemes, relative paths, paths
 * outside the roots (directly or through a link), option-like hosts.
 *
 * The redaction drops URL userinfo, the scp user and the query string;
 * the back-off key is the SHA-256 of `name NUL redacted address`, so two
 * addresses that differ only in their credentials share one key.
 */
class RemoteAddressTest extends TestCase
{
    private string $base;

    private string $roots;

    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/pp-remote-address-'.bin2hex(random_bytes(6));
        $this->roots = $this->base.'/roots';
        $this->outside = $this->base.'/outside';
        mkdir($this->roots.'/remote.git', 0755, true);
        mkdir($this->outside.'/elsewhere.git', 0755, true);
        symlink($this->outside.'/elsewhere.git', $this->roots.'/link-out.git');
        symlink($this->roots.'/remote.git', $this->roots.'/link-in.git');

        config(['project-portfolio.allowed_roots' => $this->roots]);
    }

    protected function tearDown(): void
    {
        @unlink($this->roots.'/link-out.git');
        @unlink($this->roots.'/link-in.git');
        @rmdir($this->roots.'/remote.git');
        @rmdir($this->roots);
        @rmdir($this->outside.'/elsewhere.git');
        @rmdir($this->outside);
        @rmdir($this->base);
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function accepted(): array
    {
        return [
            'https'                    => ['https://example.test/org/repo.git', 'https'],
            'https with credentials'   => ['https://someone:s3cr3t@example.test/org/repo.git', 'https'],
            'https with a token'       => ['https://ghp_abc0123456789@example.test/org/repo.git', 'https'],
            'https with a port'        => ['https://example.test:8443/repo.git', 'https'],
            'http'                     => ['http://127.0.0.1:18080/repo.git', 'http'],
            'ssh'                      => ['ssh://git@example.test/org/repo.git', 'ssh'],
            'ssh with a port'          => ['ssh://example.test:2222/srv/repo.git', 'ssh'],
            'git'                      => ['git://example.test/repo.git', 'git'],
            'scp-like with a user'     => ['git@example.test:org/repo.git', 'scp'],
            'scp-like without a user'  => ['example.test:org/repo.git', 'scp'],
            'scp-like absolute path'   => ['example.test:/srv/repo.git', 'scp'],
        ];
    }

    #[DataProvider('accepted')]
    #[Test]
    public function a_supported_network_address_is_accepted(string $address, string $kind): void
    {
        $this->assertSame($kind, RemoteAddress::classify($address));
    }

    #[Test]
    public function a_local_path_inside_the_roots_is_accepted(): void
    {
        $this->assertSame('local', RemoteAddress::classify($this->roots.'/remote.git'));
        $this->assertSame('local', RemoteAddress::classify('file://'.$this->roots.'/remote.git'));
        $this->assertSame('local', RemoteAddress::classify($this->roots.'/link-in.git'), 'a link inside the roots to a path inside them');
    }

    /** @return array<string, array{0: string}> */
    public static function refusedNetwork(): array
    {
        return [
            'ext:: helper'                 => ['ext::sh -c touch% /tmp/pwned'],
            'fd:: helper'                  => ['fd::3'],
            'another helper'               => ['x::y'],
            'helper with an address'       => ['evil::https://example.test/repo.git'],
            'unknown scheme'               => ['foo://example.test/repo.git'],
            'ftp scheme'                   => ['ftp://example.test/repo.git'],
            'ssh option as host'           => ['ssh://-oProxyCommand=touch%20pwned/x'],
            'ssh host starting with -'     => ['ssh://-host.example/x'],
            'ssh user then option host'    => ['ssh://git@-oProxyCommand=x/repo.git'],
            'git host starting with -'     => ['git://-host.example/x'],
            'https host starting with -'   => ['https://-host.example/x'],
            'scp host starting with -'     => ['-oProxyCommand=x:repo.git'],
            'scp with a slash before :'    => ['some/dir:repo.git'],
            'scp with ::'                  => ['host::repo.git'],
            'relative path'                => ['relative/repo.git'],
            'dot-relative path'            => ['../repo.git'],
            'empty'                        => [''],
        ];
    }

    #[DataProvider('refusedNetwork')]
    #[Test]
    public function an_unsupported_address_is_refused(string $address): void
    {
        $this->assertNull(RemoteAddress::classify($address));
    }

    #[Test]
    public function a_local_path_outside_the_roots_is_refused(): void
    {
        $this->assertNull(RemoteAddress::classify($this->outside.'/elsewhere.git'), 'an absolute path outside the roots');
        $this->assertNull(RemoteAddress::classify('file://'.$this->outside.'/elsewhere.git'), 'a file:// address outside the roots');
        $this->assertNull(RemoteAddress::classify($this->roots.'/link-out.git'), 'a link inside the roots pointing outside');
        $this->assertNull(RemoteAddress::classify('file://'.$this->roots.'/link-out.git'), 'the same link as a file:// address');
        $this->assertNull(RemoteAddress::classify($this->roots.'/missing.git'), 'a path inside the roots that does not exist');
    }

    #[Test]
    public function with_no_allowed_roots_no_local_path_is_accepted(): void
    {
        config(['project-portfolio.allowed_roots' => '']);

        $this->assertNull(RemoteAddress::classify($this->roots.'/remote.git'));
        $this->assertSame('https', RemoteAddress::classify('https://example.test/repo.git'), 'network addresses do not depend on the roots');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function redactions(): array
    {
        return [
            'user and password'   => ['https://user:pw@h.example/r.git', 'https://h.example/r.git'],
            'token as user'       => ['https://ghp_x@h.example/r.git', 'https://h.example/r.git'],
            'user only on http'   => ['http://someone@h.example:8080/r.git', 'http://h.example:8080/r.git'],
            'ssh user'            => ['ssh://git@h.example:22/r.git', 'ssh://h.example:22/r.git'],
            'scp user'            => ['user@host.example:path/r.git', 'host.example:path/r.git'],
            'query string'        => ['https://h.example/r.git?token=abc&x=1', 'https://h.example/r.git'],
            'userinfo and query'  => ['https://u:p@h.example/r.git?sig=1', 'https://h.example/r.git'],
            'nothing to remove'   => ['https://h.example/r.git', 'https://h.example/r.git'],
            'scp without user'    => ['host.example:path/r.git', 'host.example:path/r.git'],
            'a local path'        => ['/srv/repos/r.git', '/srv/repos/r.git'],
        ];
    }

    #[DataProvider('redactions')]
    #[Test]
    public function the_redaction_removes_credentials_and_query_strings(string $address, string $redacted): void
    {
        $this->assertSame($redacted, RemoteAddress::redact($address));
    }

    #[Test]
    public function the_remote_key_is_the_hash_of_the_name_and_the_redacted_address(): void
    {
        $this->assertSame(
            hash('sha256', "origin\0https://h.example/r.git"),
            RemoteAddress::remoteKey('origin', 'https://user:pw@h.example/r.git'),
        );
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', RemoteAddress::remoteKey('origin', 'https://h.example/r.git'));
    }

    #[Test]
    public function two_addresses_that_differ_only_in_credentials_share_one_key(): void
    {
        $this->assertSame(hash('sha256', "origin\0https://h.example/r.git"), RemoteAddress::remoteKey('origin', 'https://alice:one@h.example/r.git'));
        $this->assertSame(
            RemoteAddress::remoteKey('origin', 'https://alice:one@h.example/r.git'),
            RemoteAddress::remoteKey('origin', 'https://bob:two@h.example/r.git'),
        );
        $this->assertSame(
            RemoteAddress::remoteKey('origin', 'git@h.example:r.git'),
            RemoteAddress::remoteKey('origin', 'h.example:r.git'),
        );
    }

    #[Test]
    public function another_name_or_another_address_gives_another_key(): void
    {
        $key = RemoteAddress::remoteKey('origin', 'https://h.example/r.git');

        $this->assertNotSame($key, RemoteAddress::remoteKey('upstream', 'https://h.example/r.git'));
        $this->assertNotSame($key, RemoteAddress::remoteKey('origin', 'https://h.example/other.git'));
        $this->assertNotSame(
            RemoteAddress::remoteKey('ab', 'c'),
            RemoteAddress::remoteKey('a', 'bc'),
            'the NUL separator keeps the name and the address apart'
        );
    }
}
