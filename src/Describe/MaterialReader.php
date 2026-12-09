<?php

namespace ClarionApp\ProjectPortfolio\Describe;

use ClarionApp\ProjectPortfolio\Git\GitFailure;
use ClarionApp\ProjectPortfolio\Git\StatusParser;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Scan\CheckTimeout;
use ClarionApp\ProjectPortfolio\Scan\FileLister;
use ClarionApp\ProjectPortfolio\Scan\GateResult;
use ClarionApp\ProjectPortfolio\Scan\ProjectGates;
use ClarionApp\ProjectPortfolio\Scan\SecretPatterns;

/**
 * Reads the material of this node's location of a project, under the same
 * gates as the scan (`ProjectGates`), all within the gates'
 * `check_seconds` deadline:
 *
 * - the file list through the same git listing and `FileLister` as the
 *   scan (ignore rules, secret patterns, no links, regular files only);
 * - the README and manifests through `MaterialFiles`, and their
 *   fingerprint, which equals the one the scan stores for the same files;
 * - the top-level names: the first component of each listed file,
 *   directories marked `/`, sorted, at most 200, each at most 255
 *   characters;
 * - for a git project with a HEAD, the last 20 commit subjects.
 *
 * A gate failure, a git failure or the deadline is `refused` with the
 * check's code; a directory that no longer exists is `refused` as
 * `directory_missing`; an empty listing is `nothing`. Read-only: nothing
 * is written and nothing read is kept.
 */
final class MaterialReader
{
    private const MAX_NAMES = 200;

    private const NAME_MAX_CHARACTERS = 255;

    public static function read(string $nodeId, string $projectId): MaterialOutcome
    {
        $row = ProjectLocation::where('node_id', $nodeId)->where('project_id', $projectId)->first();
        if ($row === null) {
            return MaterialOutcome::refused(MaterialOutcome::DIRECTORY_MISSING);
        }

        $gate = ProjectGates::open($row);
        if (!$gate->ok) {
            return MaterialOutcome::refused(
                $gate->isMissing() ? MaterialOutcome::DIRECTORY_MISSING : (string) $gate->code,
            );
        }

        try {
            return self::readOpen($gate);
        } catch (CheckTimeout) {
            return MaterialOutcome::refused('check_timeout');
        } catch (GitFailure $e) {
            return MaterialOutcome::refused($e->code());
        }
    }

    private static function readOpen(GateResult $gate): MaterialOutcome
    {
        $path = (string) $gate->path;
        $runner = $gate->runner;
        $repo = $gate->repository;
        $isGit = $gate->kind === 'git' && $repo !== null;

        $list = $isGit
            ? $runner->lsFiles($path, $repo, SecretPatterns::pathspecs())
            : $runner->lsFilesPlain($path, SecretPatterns::pathspecs());
        $files = (new FileLister())->list($path, $list);
        self::within($gate->deadline);

        if ($files === []) {
            return MaterialOutcome::nothing();
        }

        $parts = MaterialFiles::read($path, MaterialFiles::select($files));
        self::within($gate->deadline);
        $fingerprint = MaterialFingerprint::of($parts['readme'], $parts['manifests']);

        $subjects = [];
        if ($isGit) {
            $state = (new StatusParser())->parse($runner->status($path, $repo));
            self::within($gate->deadline);
            if ($state['oid'] !== null) {
                $subjects = $runner->recentSubjects($path, $repo);
                self::within($gate->deadline);
            }
        }

        $readme = $parts['readme'] === null
            ? null
            : ['name' => $parts['readme']['name'], 'text' => Material::clean($parts['readme']['text'])];
        $manifests = array_map(
            static fn (array $m): array => ['name' => $m['name'], 'text' => Material::clean($m['text'])],
            $parts['manifests'],
        );

        return MaterialOutcome::ready(new Material(
            readme: $readme,
            manifests: $manifests,
            names: self::topLevelNames($files),
            subjects: $subjects,
            fingerprint: $fingerprint,
        ));
    }

    /**
     * The distinct first components of the listed files, directories
     * marked `/`, cleaned, cut, sorted, at most MAX_NAMES.
     *
     * @param list<array{path: string, size: int, mtime: int}> $files
     * @return list<string>
     */
    private static function topLevelNames(array $files): array
    {
        $names = [];
        foreach ($files as $file) {
            $at = strpos($file['path'], '/');
            $name = $at === false ? $file['path'] : substr($file['path'], 0, $at).'/';
            $name = mb_substr(Material::cleanLine($name), 0, self::NAME_MAX_CHARACTERS, 'UTF-8');
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        $names = array_keys($names);
        $names = array_map('strval', $names); // numeric names come back as integer keys
        sort($names, SORT_STRING);

        return array_slice($names, 0, self::MAX_NAMES);
    }

    private static function within(float $deadline): void
    {
        if (microtime(true) > $deadline) {
            throw new CheckTimeout();
        }
    }
}
