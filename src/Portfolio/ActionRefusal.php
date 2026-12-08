<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * Thrown by ProjectActions when an action is refused 409. The reason is one
 * of the API's fixed 409 codes; the controller answers it with the fixed
 * sentence (≤ 255, no path, user or node id).
 */
class ActionRefusal extends \Exception
{
    /** The API's fixed 409 sentences (contracts/api.md). */
    private const SENTENCES = [
        'not_on_this_node' => "This project's directory is on another of your nodes. Open the portfolio on that node to check, pause or resume it.",
        'paused'           => 'This project is paused. Resume it to check it.',
        'needs_re_add'     => "This node no longer has this project's directory on record. Add the same path again to resume checking.",
        'already_held_here' => 'This project is already held by this node at that directory.',
    ];

    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct(self::sentence($reason));
    }

    /** The fixed sentence for the reason. */
    public static function sentence(string $reason): string
    {
        return self::SENTENCES[$reason];
    }
}
