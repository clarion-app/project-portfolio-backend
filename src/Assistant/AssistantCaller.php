<?php

namespace ClarionApp\ProjectPortfolio\Assistant;

use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Throwable;

/**
 * Tells whether a request was made by the assistant, from the name of the
 * access token it was authenticated with.
 *
 * The name is the one llm-client's McpToolExecutor gives the Passport
 * personal access token it mints for every assistant call (execute_operation,
 * a confirmed call, the tool server, the stream handler's direct execution,
 * scheduler conditions). It is compared exactly. The screens use tokens with
 * 80 random characters as their name or Passport's cookie TransientToken,
 * which has no name, so neither is the assistant.
 *
 * When an AccessToken's name cannot be read (its row cannot be fetched),
 * the caller is treated as the assistant: the refusal fails closed, and the
 * owner's screens, which reach the same routes with the same kind of token,
 * are refused only on routes the assistant is not offered and only while
 * that read fails.
 *
 * The refusal therefore depends on llm-client keeping that name: if it
 * renames the token, or another way of calling the API for the assistant
 * appears, assistant calls are no longer recognised and the refusal fails
 * open to the denylist and confirmation alone. The real-database execution
 * test mints the token with llm-client's real factory to catch a rename
 * when this package's dependencies are updated.
 */
final class AssistantCaller
{
    /** The name llm-client gives the access token it mints for every assistant call. */
    public const TOKEN_NAME = 'McpToolCall';

    /**
     * True when the request's user carries an access token whose name is
     * exactly TOKEN_NAME. A Passport AccessToken built by the guard reads
     * its name from its stored row, once.
     *
     * Fails closed for Passport access tokens, the kind llm-client mints for
     * the assistant: when reading such a token's name throws, the caller is
     * treated as the assistant, so a route it is not offered is refused. A
     * cookie token, a user holding no token, a user that cannot carry one
     * and no user are not the assistant, without any read. Never throws.
     */
    public function isAssistant(Request $request): bool
    {
        try {
            $user = $request->user();
        } catch (Throwable) {
            return false;
        }

        if (! is_object($user) || ! method_exists($user, 'token')) {
            return false;
        }

        try {
            $token = $user->token();
        } catch (Throwable) {
            return false;
        }

        if ($token instanceof AccessToken) {
            try {
                return $token->name === self::TOKEN_NAME;
            } catch (Throwable) {
                return true;
            }
        }

        if (! is_object($token)) {
            return false;
        }

        try {
            return isset($token->name) && $token->name === self::TOKEN_NAME;
        } catch (Throwable) {
            return false;
        }
    }
}
