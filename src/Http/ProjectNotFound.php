<?php

namespace ClarionApp\ProjectPortfolio\Http;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The answer to a lookup of a project that is not in the caller's portfolio.
 *
 * Thrown by every owner-scoped project lookup that reaches the exception
 * handler: `ProjectController::find()` and `ProjectMover`'s locked lookup
 * (which can find nothing only when the project is removed between the
 * controller's lookup and the lock). An unknown id, another owner's project
 * and a removed one give the same answer.
 *
 * render() answers 404 with one fixed sentence in the `message` key, the
 * shape Laravel's own not-found answer has. Laravel calls an exception's own
 * render() before any debug formatting, so the body is the same with
 * `app.debug` on or off: no model class, id, file path or trace reaches a
 * screen or the assistant.
 *
 * Not reported (ShouldntReport): a project that is not there is an ordinary
 * answer, as Laravel treats its own ModelNotFoundException.
 */
class ProjectNotFound extends RuntimeException implements ShouldntReport
{
    public const MESSAGE = 'No project with this id is in your portfolio.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => self::MESSAGE], 404);
    }
}
