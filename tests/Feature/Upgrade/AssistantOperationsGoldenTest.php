<?php

namespace Tests\Feature\Upgrade;

use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Support\UpgradeFixtures;
use Tests\TestCase;

/**
 * The package's operations in the node's API description, as the assistant
 * reads them, compared with what the Laravel 11 line described
 * (tests/Fixtures/upgrade/operations.json): for every operation under the
 * package's path prefix, in document order, its operationId, method, path,
 * summary, description and parameters.
 *
 * The description is generated the way the fixture's was: the package's and
 * Scramble's providers in the node's boot order, through the backend's
 * DocumentationService. Objects are compared with their keys sorted at every
 * depth (the fixture stores them so); lists keep their order.
 */
class AssistantOperationsGoldenTest extends TestCase
{
    use GeneratesApiDescription;

    private const FIXTURE = 'operations.json';

    #[Test]
    public function every_package_operation_is_described_as_on_laravel_11(): void
    {
        $fixture = UpgradeFixtures::load(self::FIXTURE);
        $this->assertSame(self::PACKAGE_PATH, $fixture['path_prefix'], 'premise: the fixture covers this package\'s prefix');
        $this->assertSame(self::NODE_ORDER, $fixture['boot_order'], 'premise: the fixture was generated in the node\'s boot order');
        $this->assertNotEmpty($fixture['operations'], 'premise: the fixture holds operations');

        $this->useBootOrder($fixture['boot_order']);
        $now = $this->operationTuples();

        $this->assertSame(
            array_map(static fn (array $o): string => "{$o['method']} {$o['path']} {$o['operationId']}", $fixture['operations']),
            array_map(static fn (array $o): string => "{$o['method']} {$o['path']} {$o['operationId']}", $now),
            'the same operations, in the same document order',
        );

        foreach ($fixture['operations'] as $i => $expected) {
            $this->assertSame(
                self::canonical($expected),
                self::canonical($now[$i]),
                "operation {$expected['operationId']} ({$expected['method']} {$expected['path']}) is described as on Laravel 11",
            );
        }
    }

    /**
     * Every operation under the package prefix, in document order.
     *
     * @return list<array<string, mixed>>
     */
    private function operationTuples(): array
    {
        $operations = [];
        foreach ($this->description()['paths'] ?? [] as $path => $methods) {
            if ($path !== self::PACKAGE_PATH && ! str_starts_with($path, self::PACKAGE_PATH.'/')) {
                continue;
            }
            foreach ($methods as $method => $details) {
                if (! is_array($details) || ! isset($details['operationId'])) {
                    continue;
                }
                $operations[] = [
                    'description' => $details['description'] ?? null,
                    'method'      => strtoupper((string) $method),
                    'operationId' => $details['operationId'],
                    'parameters'  => $details['parameters'] ?? [],
                    'path'        => $path,
                    'summary'     => $details['summary'] ?? null,
                ];
            }
        }

        return $operations;
    }

    /** JSON text with object keys sorted at every depth, lists in order. */
    private static function canonical(array $value): string
    {
        return json_encode(self::sortKeys($value), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
