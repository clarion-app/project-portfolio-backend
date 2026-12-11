<?php

namespace Tests\Support;

use InvalidArgumentException;

/**
 * The recorded decision about which portfolio operations the assistant is
 * offered, written out as literals once for every test that pins it.
 *
 * Nothing here is read from the package's source: a test that built its
 * expectation from the production constants would pass whatever they said.
 * Changing a row here is a deliberate decision, made together with the
 * offering in src/Assistant and the controller docblocks.
 */
final class PortfolioOperations
{
    /**
     * Every portfolio operation as it appears in the generated description
     * (paths without the `api` prefix): operationId, method, path, offered.
     * The first four are the only ones offered to the assistant.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: bool}>
     */
    public const ROWS = [
        ['projectPortfolio.projects.index', 'GET', '/clarion-app/project-portfolio/projects', true],
        ['projectPortfolio.projects.show', 'GET', '/clarion-app/project-portfolio/projects/{id}', true],
        ['projectPortfolio.projects.changeNotes', 'GET', '/clarion-app/project-portfolio/projects/{id}/change-notes', true],
        ['projectPortfolio.projects.check', 'POST', '/clarion-app/project-portfolio/projects/{id}/check', true],
        ['projectPortfolio.projects.store', 'POST', '/clarion-app/project-portfolio/projects', false],
        ['projectPortfolio.projects.update', 'PATCH', '/clarion-app/project-portfolio/projects/{id}', false],
        ['projectPortfolio.projects.remove', 'DELETE', '/clarion-app/project-portfolio/projects/{id}', false],
        ['projectPortfolio.projects.pause', 'POST', '/clarion-app/project-portfolio/projects/{id}/pause', false],
        ['projectPortfolio.projects.resume', 'POST', '/clarion-app/project-portfolio/projects/{id}/resume', false],
        ['projectPortfolio.projects.pulling', 'PUT', '/clarion-app/project-portfolio/projects/{id}/pulling', false],
        ['projectPortfolio.projects.pull', 'POST', '/clarion-app/project-portfolio/projects/{id}/pull', false],
        ['projectPortfolio.projects.move', 'POST', '/clarion-app/project-portfolio/projects/{id}/move', false],
        ['projectPortfolio.settings.show', 'GET', '/clarion-app/project-portfolio/settings/analysis-model', false],
        ['projectPortfolio.settings.update', 'PUT', '/clarion-app/project-portfolio/settings/analysis-model', false],
        ['projectPortfolio.settings.clear', 'DELETE', '/clarion-app/project-portfolio/settings/analysis-model', false],
        ['projectPortfolio.settings.test', 'POST', '/clarion-app/project-portfolio/settings/analysis-model/test', false],
        ['projectPortfolio.settings.testResult', 'GET', '/clarion-app/project-portfolio/settings/analysis-model/test', false],
        ['projectPortfolio.nodeSettings.show', 'GET', '/clarion-app/project-portfolio/settings/node', false],
        ['projectPortfolio.nodeSettings.update', 'PUT', '/clarion-app/project-portfolio/settings/node/{setting}', false],
        ['projectPortfolio.nodeSettings.reset', 'DELETE', '/clarion-app/project-portfolio/settings/node/{setting}', false],
        ['projectPortfolio.nodeSettings.addLocation', 'POST', '/clarion-app/project-portfolio/settings/node/allowed-locations', false],
        ['projectPortfolio.nodeSettings.removal', 'GET', '/clarion-app/project-portfolio/settings/node/allowed-locations/{key}/removal', false],
        ['projectPortfolio.nodeSettings.removeLocation', 'DELETE', '/clarion-app/project-portfolio/settings/node/allowed-locations/{key}', false],
    ];

    /**
     * The summaries of the four offered operations, as the generated
     * description carries them (the generator drops a final period).
     *
     * @var array<string, string>
     */
    public const OFFERED_SUMMARIES = [
        'projectPortfolio.projects.index'       => 'List the owner\'s projects with the facts stored for each: last change time, branch, uncommitted work, languages, activity state (active, quiet or dormant), short description and latest change note, and whether it is paused, missing or waiting for its summary',
        'projectPortfolio.projects.show'        => 'Show one of the owner\'s projects by id with the facts stored for it: last change time, branch, uncommitted work, languages, activity state (active, quiet or dormant), short description and latest change note, and whether it is paused, missing or waiting for its summary',
        'projectPortfolio.projects.changeNotes' => 'List one project\'s change notes by id, newest first: dated plain-language notes describing the changes made to the project over each period; pass before to read older notes',
        'projectPortfolio.projects.check'       => 'Scan one project the owner already added, by id, now instead of waiting for its schedule, so its stored facts are refreshed; it only checks the existing project and does not add, move, pull, pause or otherwise change it',
    ];

    /**
     * The first sentence of each operation not offered, which opens its
     * description for people.
     *
     * @var array<string, string>
     */
    public const FIRST_SENTENCES = [
        'projectPortfolio.projects.store'      => 'Add a directory on this node to the owner\'s portfolio and queue its first check.',
        'projectPortfolio.projects.update'     => 'Rename one of the owner\'s projects.',
        'projectPortfolio.projects.remove'     => 'Remove one of the owner\'s projects from the portfolio.',
        'projectPortfolio.projects.pause'      => 'Pause the scheduled checks of one of the owner\'s projects on this node.',
        'projectPortfolio.projects.resume'     => 'Resume the scheduled checks of a paused project on this node and queue a check.',
        'projectPortfolio.projects.pulling'    => 'Switch pulling of git updates on or off for one project on this node.',
        'projectPortfolio.projects.pull'       => 'Pull git updates for one project now, when its branch can fast-forward.',
        'projectPortfolio.projects.move'       => 'Move one of the owner\'s projects to this node, or point it at another directory on this node.',
        'projectPortfolio.settings.show'       => 'Show this node\'s analysis model setting for the owner.',
        'projectPortfolio.settings.update'     => 'Choose the model server and model that write project descriptions and change notes on this node.',
        'projectPortfolio.settings.clear'      => 'Clear this node\'s analysis model setting for the owner.',
        'projectPortfolio.settings.test'       => 'Start a test of the chosen analysis model.',
        'projectPortfolio.settings.testResult' => 'Show the result of the latest analysis model test.',
        'projectPortfolio.nodeSettings.show'        => 'Show this node\'s portfolio settings: allowed locations, pulling, intervals and model request limits.',
        'projectPortfolio.nodeSettings.update'      => 'Save one of this node\'s portfolio settings.',
        'projectPortfolio.nodeSettings.reset'       => 'Reset one of this node\'s portfolio settings to the node\'s configuration.',
        'projectPortfolio.nodeSettings.addLocation' => 'Add an allowed location on this node.',
        'projectPortfolio.nodeSettings.removal'     => 'Count this node\'s projects that only this allowed location allows.',
        'projectPortfolio.nodeSettings.removeLocation' => 'Remove an allowed location on this node.',
    ];

    /** The node setting a `{setting}` path parameter is filled with. */
    public const SAMPLE_SETTING = 'scan_interval_minutes';

    /**
     * The allowed location key a `{key}` path parameter is filled with when
     * the caller names none: 64 lowercase hex characters, the only shape the
     * route takes (the sha256 of "/srv/sample-location").
     */
    public const SAMPLE_KEY = '5acdbafce634cffe5af222dd9c4ae4a400d5b23b2a8ad7cc56269ec3ad19ae69';

    /** The sentence that closes the description of every operation not offered. */
    public const NOT_OFFERED_MARK = 'Not offered to the assistant.';

    /** The addresses the package adds to the assistant's execution denylist. */
    public const DENYLIST = [
        '/clarion-app/project-portfolio/projects/*/pause*',
        '/api/clarion-app/project-portfolio/projects/*/pause*',
        '/clarion-app/project-portfolio/projects/*/resume*',
        '/api/clarion-app/project-portfolio/projects/*/resume*',
        '/clarion-app/project-portfolio/projects/*/pull*',
        '/api/clarion-app/project-portfolio/projects/*/pull*',
        '/clarion-app/project-portfolio/projects/*/move*',
        '/api/clarion-app/project-portfolio/projects/*/move*',
        '/clarion-app/project-portfolio/settings*',
        '/api/clarion-app/project-portfolio/settings*',
    ];

    /** The two whole-package patterns the package added before, which must be gone. */
    public const OLD_WHOLE_PACKAGE_PATTERNS = [
        '/clarion-app/project-portfolio*',
        '/api/clarion-app/project-portfolio*',
    ];

    /** The answer to the assistant's call of an operation it is not offered (403). */
    public const REFUSAL = [
        'reason'  => 'not_offered_to_assistant',
        'message' => 'The assistant cannot do this. The owner can do it on the Portfolio screens.',
    ];

    /** The answer to a lookup of a project that is not in the caller's portfolio (404). */
    public const NOT_FOUND = [
        'message' => 'No project with this id is in your portfolio.',
    ];

    /** The name llm-client gives the access token of every assistant call. */
    public const TOKEN_NAME = 'McpToolCall';

    /** Words a search must not answer with any portfolio operation but the four offered. */
    public const FORBIDDEN_SEARCH_WORDS = ['add', 'remove', 'delete', 'pause', 'rename', 'move', 'pull', 'model', 'settings'];

    /** @return list<array{0: string, 1: string, 2: string, 3: bool}> */
    public static function offeredRows(): array
    {
        return self::nonEmpty(array_values(array_filter(self::ROWS, fn (array $row) => $row[3])), 'offered rows');
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: bool}> */
    public static function notOfferedRows(): array
    {
        return self::nonEmpty(array_values(array_filter(self::ROWS, fn (array $row) => ! $row[3])), 'rows not offered');
    }

    /** @return array{0: string, 1: string, 2: string, 3: bool} */
    public static function row(string $operationId): array
    {
        foreach (self::ROWS as $row) {
            if ($row[0] === $operationId) {
                return $row;
            }
        }

        throw new InvalidArgumentException("No portfolio operation is recorded with the id {$operationId}.");
    }

    /**
     * The URL the row is served at (`/api` + its path), with `{id}` filled
     * in, `{setting}` filled with SAMPLE_SETTING and `{key}` with $key
     * (SAMPLE_KEY when none is given).
     *
     * @param array{0: string, 1: string, 2: string, 3: bool} $row
     */
    public static function pathFor(array $row, ?string $id = null, ?string $key = null): string
    {
        $path = '/api'.$row[2];

        if (str_contains($path, '{id}')) {
            if ($id === null) {
                throw new InvalidArgumentException("{$row[0]} needs a project id.");
            }
            $path = str_replace('{id}', $id, $path);
        }

        return str_replace(['{setting}', '{key}'], [self::SAMPLE_SETTING, $key ?? self::SAMPLE_KEY], $path);
    }

    /**
     * A request body the row's own request rules accept. The add and the
     * move need `path` (a directory under the allowed roots), the allowed
     * location add a `path` not listed yet; the model
     * save and test need `server_id` and `model`; a node setting save
     * needs a `value` for SAMPLE_SETTING.
     *
     * @param array{0: string, 1: string, 2: string, 3: bool} $row
     * @param array<string, mixed>                           $values
     * @return array<string, mixed>
     */
    public static function bodyFor(array $row, array $values = []): array
    {
        return match ($row[0]) {
            'projectPortfolio.projects.store',
            'projectPortfolio.projects.move',
            'projectPortfolio.nodeSettings.addLocation' => ['path' => self::required($row, $values, 'path')],
            'projectPortfolio.projects.update'   => ['name' => $values['name'] ?? 'Renamed project'],
            'projectPortfolio.projects.pulling'  => ['enabled' => $values['enabled'] ?? false],
            'projectPortfolio.nodeSettings.update' => ['value' => $values['value'] ?? 30],
            'projectPortfolio.settings.update',
            'projectPortfolio.settings.test'     => [
                'server_id' => self::required($row, $values, 'server_id'),
                'model'     => self::required($row, $values, 'model'),
            ],
            default                              => [],
        };
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: bool} $row
     * @param array<string, mixed>                           $values
     */
    private static function required(array $row, array $values, string $key): mixed
    {
        if (! array_key_exists($key, $values)) {
            throw new InvalidArgumentException("{$row[0]} needs a value for {$key}.");
        }

        return $values[$key];
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: bool}> $rows
     * @return list<array{0: string, 1: string, 2: string, 3: bool}>
     */
    private static function nonEmpty(array $rows, string $what): array
    {
        if ($rows === []) {
            throw new InvalidArgumentException("No {$what} are recorded.");
        }

        return $rows;
    }
}
