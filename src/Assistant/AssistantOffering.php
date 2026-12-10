<?php

namespace ClarionApp\ProjectPortfolio\Assistant;

use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;

/**
 * Document transformer deciding which Project Portfolio operations the
 * assistant is offered. The assistant's operation list is built from the
 * operations that carry a summary, so this transformer decides it.
 *
 * Default-deny: only the four read-and-refresh operations in ALLOWED (list,
 * show, change notes and scan now) keep their summary. Every other operation
 * under the package prefix, including any route added later, named or not,
 * keeps its text for people but has its summary moved into its description,
 * which closes with CLOSING. A mistyped or swapped id, method or path on an
 * allowed route hides that route instead of exposing another.
 *
 * The decision is pinned by tests/Feature/Assistant/AssistantOfferingTest
 * and AssistantIndexTest, whose expectations are literals: changing ALLOWED
 * changes those tests in the same commit.
 */
class AssistantOffering
{
    public const PREFIX = '/clarion-app/project-portfolio';

    public const CLOSING = 'Not offered to the assistant.';

    /** @var list<array{0: string, 1: string, 2: string}> operationId, method, path */
    public const ALLOWED = [
        ['projectPortfolio.projects.index', 'GET', '/clarion-app/project-portfolio/projects'],
        ['projectPortfolio.projects.show', 'GET', '/clarion-app/project-portfolio/projects/{id}'],
        ['projectPortfolio.projects.changeNotes', 'GET', '/clarion-app/project-portfolio/projects/{id}/change-notes'],
        ['projectPortfolio.projects.check', 'POST', '/clarion-app/project-portfolio/projects/{id}/check'],
    ];

    public function __invoke(OpenApi $openApi): void
    {
        foreach ($openApi->paths as $path) {
            foreach ($path->operations as $operation) {
                $documented = $this->normalise((string) ($operation->path !== '' ? $operation->path : $path->path));

                if (! $this->isPackage($documented) && ! $this->isPackage($this->normalise((string) $path->path))) {
                    continue;
                }

                if ($this->isAllowed($operation, $documented)) {
                    continue;
                }

                $this->hide($operation);
            }
        }
    }

    /**
     * Moves the summary (if any) to the head of the description with its
     * final period, keeps the developer notes after a blank line, closes
     * with CLOSING after another blank line, and clears the summary. An
     * operation already closed with CLOSING is not marked twice.
     */
    private function hide(Operation $operation): void
    {
        $description = trim((string) $operation->description);

        if (! str_ends_with($description, self::CLOSING)) {
            $parts = [];
            $summary = trim((string) $operation->summary);

            if ($summary !== '') {
                $parts[] = rtrim($summary, '.').'.';
            }
            if ($description !== '') {
                $parts[] = $description;
            }
            $parts[] = self::CLOSING;

            $operation->description(implode("\n\n", $parts));
        }

        $operation->summary('');
    }

    private function normalise(string $path): string
    {
        $path = '/'.ltrim($path, '/');

        return str_starts_with($path, '/api/') ? substr($path, 4) : $path;
    }

    private function isPackage(string $path): bool
    {
        return $path === self::PREFIX || str_starts_with($path, self::PREFIX.'/');
    }

    private function isAllowed(Operation $operation, string $path): bool
    {
        foreach (self::ALLOWED as [$id, $method, $allowedPath]) {
            if ($operation->operationId === $id
                && strcasecmp($operation->method, $method) === 0
                && $path === $allowedPath) {
                return true;
            }
        }

        return false;
    }
}
