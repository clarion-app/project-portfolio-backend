<?php

namespace ClarionApp\ProjectPortfolio\Assistant;

use Illuminate\Http\Request;

/**
 * Tells whether a request was made by the assistant, from the name of the
 * access token it was authenticated with.
 *
 * Not decided yet: every request is treated as not the assistant's.
 */
final class AssistantCaller
{
    /** The name llm-client gives the access token it mints for every assistant call. */
    public const TOKEN_NAME = 'McpToolCall';

    public function isAssistant(Request $request): bool
    {
        return false;
    }
}
