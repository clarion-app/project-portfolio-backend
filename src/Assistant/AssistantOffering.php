<?php

namespace ClarionApp\ProjectPortfolio\Assistant;

use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;

/**
 * Document transformer deciding which Project Portfolio operations the
 * assistant is offered. Default-deny: only the operations in ALLOWED are
 * left alone, and ALLOWED is empty until the offering is widened in a
 * later task. Every other operation under the package prefix keeps its
 * text for people but loses its summary, which is what the assistant's
 * operation list is built from.
 */
class AssistantOffering
{
    public const PREFIX = '/clarion-app/project-portfolio';

    /** @var list<array{0: string, 1: string, 2: string}> operationId, method, path */
    public const ALLOWED = [];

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

                $operation->summary('');
            }
        }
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
