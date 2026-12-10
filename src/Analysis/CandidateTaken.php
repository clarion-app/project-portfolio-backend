<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use RuntimeException;

/**
 * The location mark of an analysis claim was lost: it changed no row (a
 * pull took the project between the candidate read and the mark), or the
 * engine refused it with a lock conflict (the row changed after the
 * claim's snapshot). Thrown inside the lane's transaction so the whole
 * claim (the consumed token and the lane attempt included) rolls back and
 * the next round tries again with fresh candidates.
 */
final class CandidateTaken extends RuntimeException
{
}
