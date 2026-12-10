<?php

namespace Tests\Unit\Assistant;

use ClarionApp\Backend\Models\User;
use ClarionApp\ProjectPortfolio\Assistant\AssistantCaller;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\TransientToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\PassportTokens;
use Tests\TestCase;

/**
 * The assistant is recognised only by the name of the access token its
 * call was made with: exactly `McpToolCall`, the name llm-client gives the
 * token it mints for every assistant call. Any other name, a missing name,
 * a cookie token, a user that carries no token and no user at all are not
 * the assistant.
 *
 * Each named token is built both ways Passport can hand it over: with the
 * name among its attributes, and from its stored row (the guard's way),
 * where the name is read from `oauth_access_tokens`.
 */
class AssistantCallerTest extends TestCase
{
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        PassportTokens::declareTable();
    }

    /** @return array<string, array{0: ?string, 1: bool, 2: bool}> name, built from the stored row, expected */
    public static function namedTokens(): array
    {
        $names = [
            'the assistant\'s name'      => ['McpToolCall', true],
            'the name in lower case'      => ['mcptoolcall', false],
            'the name with a trailing space' => ['McpToolCall ', false],
            'a screen\'s random name'     => [Str::random(80), false],
            'no name'                     => [null, false],
        ];

        $cases = [];
        foreach ($names as $label => [$name, $expected]) {
            $cases[$label.', name among the attributes'] = [$name, false, $expected];
            $cases[$label.', name read from the stored row'] = [$name, true, $expected];
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('namedTokens')]
    public function only_a_token_named_exactly_mcp_tool_call_is_the_assistant(?string $name, bool $fromStoredRow, bool $expected): void
    {
        $user = $this->makeUser();
        $token = $fromStoredRow
            ? PassportTokens::fromStoredRow($user, $name)
            : PassportTokens::withNameAttribute($user, $name);
        $user->withAccessToken($token);

        $this->assertSame(
            $expected,
            $this->caller()->isAssistant($this->requestBy($user)),
            'a token named '.var_export($name, true).($expected ? ' is' : ' is not').' the assistant\'s'
        );
    }

    #[Test]
    public function the_stored_row_premise_holds(): void
    {
        $user = $this->makeUser();

        $this->assertSame('McpToolCall', PassportTokens::fromStoredRow($user, 'McpToolCall')->name, 'premise: the name is read from the stored row');
        $this->assertNull(PassportTokens::fromStoredRow($user, null)->name, 'premise: a token stored without a name has none');
    }

    #[Test]
    public function an_access_token_whose_name_cannot_be_read_is_treated_as_the_assistant(): void
    {
        $user = $this->makeUser();
        $token = PassportTokens::fromStoredRow($user, null);
        Schema::drop(PassportTokens::TABLE);
        $user->withAccessToken($token);

        try {
            PassportTokens::fromStoredRow($user, null);
            $this->fail('premise: the stored row can no longer be read');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e, 'premise: the stored row can no longer be read');
        }

        $this->assertTrue(
            $this->caller()->isAssistant($this->requestBy($user)),
            'an access token whose name cannot be read is treated as the assistant\'s, so a call it is not offered is refused'
        );
    }

    #[Test]
    public function a_cookie_token_is_not_the_assistant(): void
    {
        $user = $this->makeUser();
        $user->withAccessToken(new TransientToken());

        $this->assertFalse($this->caller()->isAssistant($this->requestBy($user)));
    }

    #[Test]
    public function a_user_holding_no_token_is_not_the_assistant(): void
    {
        $user = $this->makeUser();
        $user->withAccessToken(null);

        $this->assertFalse($this->caller()->isAssistant($this->requestBy($user)));
    }

    #[Test]
    public function a_user_that_cannot_carry_a_token_is_not_the_assistant(): void
    {
        $user = new GenericUser(['id' => (string) Str::uuid(), 'name' => 'McpToolCall']);

        $this->assertFalse($this->caller()->isAssistant($this->requestBy($user)));
    }

    #[Test]
    public function a_request_with_no_user_is_not_the_assistant(): void
    {
        $this->assertFalse($this->caller()->isAssistant($this->requestBy(null)));
    }

    private function caller(): AssistantCaller
    {
        return $this->app->make(AssistantCaller::class);
    }

    private function requestBy(mixed $user): Request
    {
        $request = Request::create('/api/clarion-app/project-portfolio/projects', 'POST');
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}
