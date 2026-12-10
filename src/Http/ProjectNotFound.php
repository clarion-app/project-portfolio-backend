<?php

namespace ClarionApp\ProjectPortfolio\Http;

use RuntimeException;

/**
 * The answer to a lookup of a project that is not in the caller's portfolio.
 *
 * Not thrown yet; render() leaves the answer to the default handler.
 */
class ProjectNotFound extends RuntimeException
{
    public function render(): mixed
    {
        return null;
    }
}
