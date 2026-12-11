<?php

namespace ClarionApp\ProjectPortfolio\Portfolio;

/**
 * FR-004/FR-005 (contracts/api.md): the eight add refusals, in API order, each
 * with its fixed sentence. A sentence is ≤ 255 bytes and contains no path,
 * user id or node id. The same codes, order and sentences are reused by the
 * move (R16) in a later task.
 */
enum PathRefusal: string
{
    case Invalid = 'invalid';
    case NodeNotConfigured = 'node_not_configured';
    case NoAllowedLocations = 'no_allowed_locations';
    case OutsideAllowed = 'outside_allowed';
    case NotFound = 'not_found';
    case NotDirectory = 'not_directory';
    case Unreadable = 'unreadable';
    case AlreadyAdded = 'already_added';

    public function message(): string
    {
        return match ($this) {
            self::Invalid            => 'Enter the full path of a directory, starting with "/" and no longer than 4,096 bytes.',
            self::NodeNotConfigured => 'This node has no node id yet, so it cannot hold projects. The node owner must finish the node\'s setup.',
            self::NoAllowedLocations => 'No allowed location on this node exists yet. Add one under Allowed locations on the Portfolio settings screen before adding projects.',
            self::OutsideAllowed     => 'That path lies outside the locations this node allows. They are listed under Allowed locations on the Portfolio settings screen.',
            self::NotFound          => 'That path does not exist on this node.',
            self::NotDirectory      => 'That path is not a directory.',
            self::Unreadable        => 'That directory cannot be read. The operating system account that runs Clarion\'s background work needs read access to it.',
            self::AlreadyAdded      => 'That directory is already added on this node.',
        };
    }
}
