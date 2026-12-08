<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * Thrown by ProjectAdder when the path is already added on this node (the
 * path_hash check, a live record owned by another user, or the (node_id,
 * path_hash) unique violation from a concurrent add). The controller answers
 * it with the fixed `already_added` refusal.
 */
class AlreadyAddedRefusal extends \Exception
{
}
