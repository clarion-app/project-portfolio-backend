<?php

namespace Tests\Feature\Upgrade;

use Carbon\Carbon;
use ClarionApp\Backend\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeRepositories;
use Tests\TestCase;

/**
 * What the package's GET routes answer equals what the Laravel 11 line
 * answered for the same rows (tests/Fixtures/upgrade/responses.json).
 *
 * The rows are put back exactly as Laravel 11 stored them (inserted raw, in
 * the recorded order), the directories they point at are rebuilt from the
 * recorded recipe at the recorded root, the configuration and application
 * key are the capture's, and the clock is frozen at the capture instant.
 * Then each recorded request is made again as the same user, and its
 * status and body text (key order, escapes and number forms included)
 * equal the recorded ones.
 *
 * Every GET route the package registers is among the recorded requests.
 */
class ResponseGoldenTest extends TestCase
{
    private const FIXTURE = 'responses.json';

    private const PREFIX = 'api/clarion-app/project-portfolio/';

    private ?string $root = null;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        UpgradeFixtures::useAppKey($app);
    }

    protected function tearDown(): void
    {
        try {
            Carbon::setTestNow();
            if ($this->root !== null) {
                UpgradeRepositories::remove($this->root);
                @rmdir(dirname($this->root));
            }
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function every_get_route_answers_as_on_laravel_11(): void
    {
        $fixture = UpgradeFixtures::load(self::FIXTURE);
        $this->assertSame(self::NODE_A, $fixture['node_id'], 'premise: the fixture was captured as node A');
        $this->assertSame($fixture['routes'], $this->packageGetRoutes(), 'the package\'s GET routes are the recorded ones');

        $this->root = $fixture['directory_root'];
        UpgradeRepositories::build($this->root, $fixture['directories']);
        config($fixture['config']);
        $this->asNode($fixture['node_id']);
        Carbon::setTestNow(Carbon::parse($fixture['now'], 'UTC'));

        foreach ($fixture['tables'] as $entry) {
            foreach ($entry['rows'] as $row) {
                DB::table($entry['table'])->insert($row);
            }
            $this->assertSame(count($entry['rows']), DB::table($entry['table'])->count(), "premise: {$entry['table']} holds the recorded rows");
        }

        $requested = [];
        foreach ($fixture['requests'] as $i => $request) {
            $this->assertSame('GET', $request['method'], 'premise: only GET requests are recorded');
            $user = User::query()->findOrFail($fixture['users'][$request['as']]);

            $response = $this->actingAs($user)->getJson($this->api($request['uri']));

            $what = "request {$i}: GET {$request['uri']} as {$request['as']}";
            $this->assertSame($request['status'], $response->getStatusCode(), "{$what} answers the same status");
            $this->assertSame($request['body'], (string) $response->getContent(), "{$what} answers the same body");
            $this->assertSame($request['json'], self::sortedKeys(json_decode((string) $response->getContent(), true)), "{$what} answers the same JSON");

            $requested[] = self::routeOf($request['uri'], $fixture['routes']);
        }

        $this->assertSame($fixture['routes'], array_values(array_unique(array_filter($requested))), 'every GET route is among the requests, in route order');
    }

    /** @return list<string> the package's GET routes (without the prefix), in route order */
    private function packageGetRoutes(): array
    {
        $found = [];
        foreach (app('router')->getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true) && str_starts_with($route->uri(), self::PREFIX)) {
                $found[] = substr($route->uri(), strlen(self::PREFIX));
            }
        }

        return $found;
    }

    /** The route template of $uri among $routes, or null. */
    private static function routeOf(string $uri, array $routes): ?string
    {
        $path = ltrim((string) parse_url($uri, PHP_URL_PATH), '/');
        foreach ($routes as $route) {
            $pattern = '#^'.preg_replace('#\\\\\{[a-z_]+\\\\\}#', '[^/]+', preg_quote($route, '#')).'$#';
            if (preg_match($pattern, $path) === 1) {
                return $route;
            }
        }

        return null;
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortedKeys(...), $value);
    }
}
