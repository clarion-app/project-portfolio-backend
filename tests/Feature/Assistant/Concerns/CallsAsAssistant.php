<?php

namespace Tests\Feature\Assistant\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\AccessToken;
use Tests\Support\PassportTokens;
use Tests\Support\PortfolioOperations;

/**
 * Requests sent through the kernel as the assistant or as a screen, and
 * the safety rules every failure body the portfolio sends must meet.
 *
 * The assistant is the user holding a Passport access token named
 * `McpToolCall`, built from its stored row as Passport's guard builds it;
 * a screen holds a stored token with an 80-character random name. The
 * class using this declares `oauth_access_tokens` with
 * PassportTokens::declareTable().
 */
trait CallsAsAssistant
{
    /** @var list<string> every token id and token name handed out, never to appear in a body */
    private array $tokenSecrets = [];

    /**
     * Send one request as $user holding the token of $who: `assistant` or
     * `screen`.
     *
     * @param array<string, mixed> $body
     */
    protected function sendAs(User $user, string $who, string $method, string $url, array $body = []): TestResponse
    {
        $name = match ($who) {
            'assistant' => PortfolioOperations::TOKEN_NAME,
            'screen'    => Str::random(80),
        };
        $token = PassportTokens::fromStoredRow($user, $name);
        $this->rememberSecrets($token, $name);

        $user->withAccessToken($token);
        $this->actingAs($user);

        try {
            return $this->json($method, $url, $body);
        } finally {
            $user->withAccessToken(null);
        }
    }

    /**
     * The body must be JSON with no exception, file, line or trace key at
     * any depth; no string in it may name a class, carry a `/` segment of
     * $paths (the server's own paths and the project's directory), a token
     * or any of $ids; and its message is at most 255 characters.
     *
     * @param list<string> $paths
     * @param list<string> $ids
     */
    protected function assertSafeBody(TestResponse $response, string $what, array $paths = [], array $ids = []): void
    {
        $content = (string) $response->getContent();
        $body = json_decode($content, true);
        $this->assertIsArray($body, $what.': the body is a JSON object: '.$content);

        $paths = array_merge([base_path(), sys_get_temp_dir()], $paths);
        $segments = [];
        foreach ($paths as $path) {
            foreach (array_filter(explode('/', $path), static fn (string $s): bool => $s !== '') as $segment) {
                $segments[$segment] = true;
            }
        }
        $this->assertNotSame([], $segments, 'premise: the server has paths to look for');

        $forbidden = array_values(array_filter(array_merge($ids, $this->tokenSecrets), static fn (string $s): bool => $s !== ''));

        foreach (self::stringsAndKeys($body) as [$key, $text]) {
            $this->assertNotContains(strtolower((string) $key), ['exception', 'file', 'line', 'trace'], $what.': the body carries a '.$key.' key: '.$content);
            foreach (['ClarionApp\\', 'Illuminate\\', 'Laravel\\', 'Symfony\\'] as $namespace) {
                $this->assertStringNotContainsString($namespace, $text, $what.': the body names a class: '.$content);
            }
            foreach (array_keys($segments) as $segment) {
                $this->assertStringNotContainsString('/'.$segment, $text, $what.': the body carries a segment of a server or project path: '.$content);
            }
            foreach ($forbidden as $secret) {
                $this->assertStringNotContainsString($secret, $text, $what.': the body carries an id or a token: '.$content);
            }
        }

        if (array_key_exists('message', $body)) {
            $this->assertIsString($body['message'], $what.': the message is a sentence');
            $this->assertLessThanOrEqual(255, mb_strlen($body['message']), $what.': the message is at most 255 characters');
        }
    }

    private function rememberSecrets(AccessToken $token, string $name): void
    {
        $this->tokenSecrets[] = (string) $token->oauth_access_token_id;
        if ($name !== PortfolioOperations::TOKEN_NAME) {
            $this->tokenSecrets[] = $name;
        }
    }

    /**
     * Every key and every string value (keys included as text) at any depth.
     *
     * @return list<array{0: int|string, 1: string}>
     */
    private static function stringsAndKeys(array $body): array
    {
        $found = [];
        foreach ($body as $key => $value) {
            $found[] = [$key, (string) $key];
            if (is_array($value)) {
                array_push($found, ...self::stringsAndKeys($value));
            } elseif (is_scalar($value)) {
                $found[] = [$key, (string) $value];
            }
        }

        return $found;
    }
}
