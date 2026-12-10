<?php

namespace Tests\Unit\Pull;

use ClarionApp\ProjectPortfolio\Pull\GitText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The one line of git's own text a `fetch_failed` or `update_failed`
 * sentence may carry: the first `fatal:`/`error:` line (else the last
 * non-empty line), with URL userinfo, the scp user and query strings
 * removed, a line naming a key or token dropped, and the rest cut to 200
 * characters without splitting a character.
 *
 * The inputs are literal strings built to exercise the sanitiser itself.
 * None of them claims to be git's output: the proofs that real git
 * failures come out clean are the pull's failure-text tests, which produce
 * them through git's real failure paths.
 */
class GitTextTest extends TestCase
{
    #[Test]
    public function the_first_fatal_or_error_line_is_taken(): void
    {
        $text = "warning: redirecting to somewhere\n"
            ."hint: something to try\n"
            ."error: the first failure line\n"
            ."fatal: a later failure line\n"
            ."the last line\n";

        $this->assertSame('error: the first failure line', GitText::sanitise($text));
    }

    #[Test]
    public function a_fatal_line_before_an_error_line_is_taken(): void
    {
        $this->assertSame(
            'fatal: the first failure line',
            GitText::sanitise("remote: counting\nfatal: the first failure line\nerror: a later one\n"),
        );
    }

    #[Test]
    public function without_a_failure_line_the_last_non_empty_line_is_taken(): void
    {
        $this->assertSame('the last line', GitText::sanitise("first line\nthe last line\n\n   \n"));
    }

    #[Test]
    public function url_userinfo_is_removed(): void
    {
        $this->assertSame(
            "fatal: repository 'https://example.test/org/repo.git/' not found",
            GitText::sanitise("fatal: repository 'https://someone:s3cr3t@example.test/org/repo.git/' not found\n"),
        );
        $this->assertSame(
            "fatal: unable to access 'http://example.test/r.git/': The requested URL returned error: 500",
            GitText::sanitise("fatal: unable to access 'http://someone@example.test/r.git/': The requested URL returned error: 500\n"),
        );
    }

    #[Test]
    public function the_user_of_an_scp_like_address_is_removed(): void
    {
        $out = GitText::sanitise("fatal: could not read from git@example.test:org/repo.git\n");

        $this->assertStringNotContainsString('git@', $out);
        $this->assertSame('fatal: could not read from example.test:org/repo.git', $out);
    }

    #[Test]
    public function the_query_string_of_a_url_is_removed(): void
    {
        $out = GitText::sanitise("fatal: unable to access 'https://example.test/r.git/?ref=main&sig=abc': The requested URL returned error: 500\n");

        $this->assertStringNotContainsString('sig=abc', $out);
        $this->assertStringNotContainsString('?', $out);
        $this->assertSame("fatal: unable to access 'https://example.test/r.git/': The requested URL returned error: 500", $out);
    }

    /** A line carrying key material or a token is never kept, whichever line would have been chosen. */
    #[DataProvider('secretLines')]
    #[Test]
    public function a_line_naming_a_key_or_a_token_is_dropped(string $secretLine, string $secret): void
    {
        foreach ([
            "fatal: {$secretLine}\n",
            "{$secretLine}\n",
            "remote: working\nerror: {$secretLine}\nthe last line\n",
        ] as $text) {
            $out = GitText::sanitise($text);
            $this->assertStringNotContainsString($secret, $out, 'the secret never survives');
            $this->assertStringNotContainsString($secretLine, $out, 'the whole line is dropped');
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function secretLines(): array
    {
        return [
            'private key'        => ['-----BEGIN OPENSSH PRIVATE KEY----- b3BlbnNzaC1rZXktdjEAAAAA', 'b3BlbnNzaC1rZXktdjEAAAAA'],
            'GitHub token'       => ['could not read ghp_0123456789abcdefABCDEF0123456789abcd', 'ghp_0123456789abcdefABCDEF0123456789abcd'],
            'GitHub fine token'  => ['bad github_pat_11AAAAAAA0123456789_abcdefghij', 'github_pat_11AAAAAAA0123456789_abcdefghij'],
            'GitLab token'       => ['denied for glpat-AbCdEf0123456789xyz', 'glpat-AbCdEf0123456789xyz'],
            'bearer value'       => ['sent Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.payload', 'eyJhbGciOiJIUzI1NiJ9.payload'],
            'token= value'       => ['helper said token=abcdef0123456789', 'abcdef0123456789'],
        ];
    }

    #[Test]
    public function the_line_is_cut_to_200_characters_with_four_byte_characters_intact(): void
    {
        $text = 'fatal: '.str_repeat("\u{1F600}", 300)."\n";

        $out = GitText::sanitise($text);

        $this->assertSame(200, mb_strlen($out, 'UTF-8'), 'cut to 200 characters');
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'), 'no character is split');
        $this->assertStringStartsWith('fatal: ', $out);
        $this->assertSame('fatal: '.str_repeat("\u{1F600}", 193), $out);
    }

    #[Test]
    public function control_characters_and_line_breaks_never_survive(): void
    {
        $out = GitText::sanitise("fatal: one\ttab and a bell\x07 and a carriage\rreturn\n");

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $out);
        $this->assertStringStartsWith('fatal: one', $out);
    }
}
