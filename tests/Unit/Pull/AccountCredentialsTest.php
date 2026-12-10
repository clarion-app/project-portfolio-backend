<?php

namespace Tests\Unit\Pull;

use ClarionApp\ProjectPortfolio\Git\AccountCredentials;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The account's own credential helpers: exactly the `credential.helper`
 * and `credential.<url>.helper` entries of its two global git files
 * (`<home>/.config/git/config`, then `<home>/.gitconfig`, the order git
 * itself reads them in), includes followed, in config order. Nothing else
 * from those files (aliases, url rewrites, other credential keys) and
 * nothing from any repository.
 *
 * The read runs outside any repository: a home that lies inside a
 * repository must not pick up that repository's helper, nor an
 * `includeIf "gitdir:…"` that only matches when git runs inside it.
 */
class AccountCredentialsTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/pp-account-credentials-'.bin2hex(random_bytes(6));
        mkdir($this->base, 0700, true);
        config(['project-portfolio.git_binary' => 'git']);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->base);
        parent::tearDown();
    }

    #[Test]
    public function exactly_the_helper_entries_are_returned_in_config_order_following_includes(): void
    {
        $home = $this->base.'/home';
        mkdir($home.'/.config/git', 0700, true);
        file_put_contents($home.'/.config/git/config', "[credential]\n\thelper = xdg-helper\n");
        file_put_contents($home.'/included.gitconfig', implode("\n", [
            '[credential]',
            "\thelper = included-helper",
            "\tusername = someone",
            '',
        ]));
        file_put_contents($home.'/.gitconfig', implode("\n", [
            '[alias]',
            "\tco = !echo alias-ran",
            '[url "https://rewritten.example/"]',
            "\tinsteadOf = https://original.example/",
            '[credential]',
            "\thelper = \"!f() { echo token=ACCOUNT-SECRET-123; }; f\"",
            "\tuseHttpPath = true",
            '[credential "https://Scoped.Example"]',
            "\thelper = scoped-helper",
            "\tusername = scoped-user",
            '[include]',
            "\tpath = {$home}/included.gitconfig",
            '[credential]',
            "\thelper = after-include",
            '',
        ]));

        $this->assertSame([
            ['credential.helper', 'xdg-helper'],
            ['credential.helper', '!f() { echo token=ACCOUNT-SECRET-123; }; f'],
            ['credential.https://Scoped.Example.helper', 'scoped-helper'],
            ['credential.helper', 'included-helper'],
            ['credential.helper', 'after-include'],
        ], AccountCredentials::helpers($home));
    }

    #[Test]
    public function only_the_gitconfig_file_is_read_when_the_xdg_file_is_absent(): void
    {
        $home = $this->base.'/home';
        mkdir($home, 0700, true);
        file_put_contents($home.'/.gitconfig', "[credential]\n\thelper = store\n");

        $this->assertSame([['credential.helper', 'store']], AccountCredentials::helpers($home));
    }

    #[Test]
    public function only_the_xdg_file_is_read_when_the_gitconfig_file_is_absent(): void
    {
        $home = $this->base.'/home';
        mkdir($home.'/.config/git', 0700, true);
        file_put_contents($home.'/.config/git/config', "[credential \"https://h.example\"]\n\thelper = cache\n");

        $this->assertSame([['credential.https://h.example.helper', 'cache']], AccountCredentials::helpers($home));
    }

    #[Test]
    public function neither_file_present_gives_no_helpers(): void
    {
        $home = $this->base.'/empty-home';
        mkdir($home, 0700, true);

        $this->assertSame([], AccountCredentials::helpers($home));
    }

    #[Test]
    public function a_helper_value_spanning_two_lines_is_dropped_whole(): void
    {
        $home = $this->base.'/home';
        mkdir($home, 0700, true);
        // `\n` inside a quoted git config value is a real line break in the value.
        file_put_contents($home.'/.gitconfig', implode("\n", [
            '[credential]',
            "\thelper = before",
            '[credential "https://nl.example"]',
            "\thelper = \"first\\nsecond\"",
            '[credential]',
            "\thelper = after",
            '',
        ]));
        $this->assertSame(
            "first\nsecond",
            $this->plainGitConfig(['--file', $home.'/.gitconfig', '--get', 'credential.https://nl.example.helper']),
            'premise: git reads the value with a line break in it'
        );

        $helpers = AccountCredentials::helpers($home);

        $this->assertSame([['credential.helper', 'before'], ['credential.helper', 'after']], $helpers);
        foreach ($helpers as [$key, $value]) {
            $this->assertStringNotContainsString("\n", $key);
            $this->assertStringNotContainsString("\n", $value);
            $this->assertStringNotContainsString("\0", $value);
        }
    }

    #[Test]
    public function a_home_inside_a_repository_reads_neither_its_helper_nor_a_gitdir_conditional_include(): void
    {
        $repo = $this->base.'/repo';
        mkdir($repo, 0700, true);
        $this->plainGit($repo, ['init', '-q']);
        $this->plainGit($repo, ['config', 'credential.helper', 'REPO-HELPER']);
        $home = $repo.'/home';
        mkdir($home, 0700, true);
        file_put_contents($home.'/if-repo.gitconfig', "[credential]\n\thelper = INCLUDEIF-HELPER\n");
        file_put_contents($home.'/.gitconfig', implode("\n", [
            '[credential]',
            "\thelper = account-helper",
            "[includeIf \"gitdir:{$repo}/\"]",
            "\tpath = {$home}/if-repo.gitconfig",
            '',
        ]));
        $this->assertStringContainsString(
            'INCLUDEIF-HELPER',
            $this->plainGitConfigIn($home, ['--file', $home.'/.gitconfig', '--includes', '--get-all', 'credential.helper']),
            'premise: run from inside the repository, git follows the conditional include'
        );

        $this->assertSame([['credential.helper', 'account-helper']], AccountCredentials::helpers($home));
    }

    // ------------------------------------------------------------------

    /** Plain `git config <args>` run outside any repository; its trimmed output. */
    private function plainGitConfig(array $args): string
    {
        return $this->plainGitConfigIn($this->base, $args);
    }

    /** Plain `git config <args>` run in $cwd; its output without the final line break. */
    private function plainGitConfigIn(string $cwd, array $args): string
    {
        $process = new Process(array_merge(['git', 'config'], $args), $cwd, [
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CEILING_DIRECTORIES' => dirname($this->base),
        ]);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'premise: git config '.implode(' ', $args).' ran: '.$process->getErrorOutput());

        return rtrim($process->getOutput(), "\n");
    }

    private function plainGit(string $cwd, array $args): void
    {
        $process = new Process(array_merge(['git'], $args), $cwd, [
            'GIT_CONFIG_GLOBAL'   => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
        ]);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'premise: git '.implode(' ', $args).' ran: '.$process->getErrorOutput());
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $this->removeTree($path.'/'.$name);
            }
        }
        @rmdir($path);
    }
}
