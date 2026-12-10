<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use RuntimeException;

/**
 * The location mark of an analysis claim changed no row: a pull took the
 * project between the candidate read and the mark. Thrown inside the
 * lane's transaction so the whole claim (the consumed token and the lane
 * attempt included) rolls back and is tried again with fresh candidates.
 */
final class CandidateTaken extends RuntimeException
{
}
