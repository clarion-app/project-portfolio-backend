<?php

namespace Tests\Unit\Notes;

use ClarionApp\ProjectPortfolio\Notes\NoteFingerprint;
use ClarionApp\ProjectPortfolio\Scan\Fingerprint;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The note fingerprint marks "what the project looked like" for change
 * notes.
 *
 * Git: SHA-256 over NUL-separated fields: the domain tag
 * `project-portfolio/note/git/v1`, the head oid (empty with no commits),
 * the branch token (the branch as given, or NUL + `detached` when
 * detached), then each uncommitted entry as `status NUL path`, the entries
 * sorted. Sizes and mtimes are not part of it, so a further edit to a file
 * that is already uncommitted is not a change. Leaving out secret-pattern
 * names and cutting the branch is the caller's job.
 *
 * Plain: exactly the scan's own plain fingerprint.
 */
class NoteFingerprintTest extends TestCase
{
    private const HEX64 = '/^[0-9a-f]{64}$/';

    private const HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const OTHER_HEAD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    #[Test]
    public function the_git_fingerprint_is_the_domain_tagged_sha256_of_head_branch_and_sorted_entries(): void
    {
        $entries = [
            ['status' => 'new', 'path' => 'src/b.php'],
            ['status' => 'deleted', 'path' => 'old.txt'],
            ['status' => 'modified', 'path' => 'README.md'],
        ];

        $expected = hash('sha256', implode("\0", [
            'project-portfolio/note/git/v1',
            self::HEAD,
            'main',
            'deleted', 'old.txt',
            'modified', 'README.md',
            'new', 'src/b.php',
        ]));

        $this->assertSame($expected, NoteFingerprint::git(self::HEAD, 'main', false, $entries));
    }

    #[Test]
    public function a_clean_repository_with_no_commits_and_a_detached_head_have_their_own_values(): void
    {
        $this->assertSame(
            hash('sha256', implode("\0", ['project-portfolio/note/git/v1', self::HEAD, 'main'])),
            NoteFingerprint::git(self::HEAD, 'main', false, []),
            'a clean work tree: tag, head and branch only'
        );
        $this->assertSame(
            hash('sha256', implode("\0", ['project-portfolio/note/git/v1', '', 'main'])),
            NoteFingerprint::git(null, 'main', false, []),
            'no commits: the head is empty'
        );
        $this->assertSame(
            hash('sha256', implode("\0", ['project-portfolio/note/git/v1', self::HEAD, "\0detached"])),
            NoteFingerprint::git(self::HEAD, null, true, []),
            'detached: the branch token is NUL + detached'
        );
    }

    #[Test]
    public function the_order_of_the_entries_does_not_matter(): void
    {
        $a = ['status' => 'new', 'path' => 'a.txt'];
        $b = ['status' => 'modified', 'path' => 'b.txt'];
        $c = ['status' => 'deleted', 'path' => 'c/d.txt'];

        $first = NoteFingerprint::git(self::HEAD, 'main', false, [$a, $b, $c]);

        $this->assertMatchesRegularExpression(self::HEX64, $first);
        $this->assertSame($first, NoteFingerprint::git(self::HEAD, 'main', false, [$c, $a, $b]));
        $this->assertSame($first, NoteFingerprint::git(self::HEAD, 'main', false, [$b, $c, $a]));
    }

    #[Test]
    public function the_head_the_branch_detached_and_the_uncommitted_set_each_change_it(): void
    {
        $entries = [['status' => 'modified', 'path' => 'a.txt']];
        $base = NoteFingerprint::git(self::HEAD, 'main', false, $entries);
        $this->assertMatchesRegularExpression(self::HEX64, $base);

        $variants = [
            'another head'                 => NoteFingerprint::git(self::OTHER_HEAD, 'main', false, $entries),
            'another branch'               => NoteFingerprint::git(self::HEAD, 'feature', false, $entries),
            'detached at the same head'    => NoteFingerprint::git(self::HEAD, null, true, $entries),
            'no commits'                   => NoteFingerprint::git(null, 'main', false, $entries),
            'one more uncommitted file'    => NoteFingerprint::git(self::HEAD, 'main', false, [...$entries, ['status' => 'new', 'path' => 'b.txt']]),
            'no uncommitted file'          => NoteFingerprint::git(self::HEAD, 'main', false, []),
            'the same file, now deleted'   => NoteFingerprint::git(self::HEAD, 'main', false, [['status' => 'deleted', 'path' => 'a.txt']]),
            'another file, same status'    => NoteFingerprint::git(self::HEAD, 'main', false, [['status' => 'modified', 'path' => 'b.txt']]),
        ];

        foreach ($variants as $name => $value) {
            $this->assertMatchesRegularExpression(self::HEX64, $value, $name);
            $this->assertNotSame($base, $value, "{$name} is a change");
        }
        $this->assertCount(count($variants), array_unique($variants), 'every variant has its own value');
    }

    #[Test]
    public function a_branch_named_detached_is_not_a_detached_head(): void
    {
        $named = NoteFingerprint::git(self::HEAD, 'detached', false, []);
        $detached = NoteFingerprint::git(self::HEAD, null, true, []);

        $this->assertMatchesRegularExpression(self::HEX64, $named);
        $this->assertNotSame($named, $detached);
    }

    #[Test]
    public function sizes_and_mtimes_do_not_change_it(): void
    {
        $before = NoteFingerprint::git(self::HEAD, 'main', false, [
            ['status' => 'modified', 'path' => 'a.txt', 'size' => 10, 'mtime' => 1767225600],
        ]);
        $after = NoteFingerprint::git(self::HEAD, 'main', false, [
            ['status' => 'modified', 'path' => 'a.txt', 'size' => 99, 'mtime' => 1767229999],
        ]);
        $bare = NoteFingerprint::git(self::HEAD, 'main', false, [
            ['status' => 'modified', 'path' => 'a.txt'],
        ]);

        $this->assertMatchesRegularExpression(self::HEX64, $before);
        $this->assertSame($before, $after, 'a further edit to an uncommitted file is not a change');
        $this->assertSame($before, $bare, 'only status and path are read');
    }

    #[Test]
    public function the_plain_fingerprint_is_the_scans_own(): void
    {
        $files = [
            ['path' => 'b.txt', 'size' => 3, 'mtime' => 1767225600],
            ['path' => 'a/c.md', 'size' => 10, 'mtime' => 1767225660],
            ['path' => "caf\xe9.txt", 'size' => 0, 'mtime' => 1767225720],
        ];

        $this->assertSame(Fingerprint::plain($files), NoteFingerprint::plain($files));
        $this->assertSame(Fingerprint::plain([]), NoteFingerprint::plain([]), 'an empty directory');
        $this->assertMatchesRegularExpression(self::HEX64, NoteFingerprint::plain($files));
    }
}
