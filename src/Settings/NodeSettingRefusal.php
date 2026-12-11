<?php

namespace ClarionApp\ProjectPortfolio\Settings;

/**
 * The refusals of a change to this node's portfolio settings. Each
 * sentence is fixed, at most 255 characters, and names no path, user id,
 * node id or environment variable.
 */
enum NodeSettingRefusal: string
{
    case NodeNotConfigured = 'node_not_configured';
    case PullEnabledInvalid = 'pull_enabled_invalid';
    case PullIntervalInvalid = 'pull_interval_invalid';
    case ScanIntervalInvalid = 'scan_interval_invalid';
    case RequestsPerRunInvalid = 'requests_per_run_invalid';
    case RequestsPerDayInvalid = 'requests_per_day_invalid';
    case LocationInvalid = 'location_invalid';
    case LocationListed = 'location_listed';
    case TooManyLocations = 'too_many_locations';
    case ConfirmWholeDisk = 'confirm_whole_disk';
    case ConfiguredLocationsUnsavable = 'configured_locations_unsavable';
    case LocationNotListed = 'location_not_listed';

    public function message(): string
    {
        return match ($this) {
            self::NodeNotConfigured            => 'This node has no node id yet, so its portfolio settings cannot be changed here. The node owner must finish the node\'s setup.',
            self::PullEnabledInvalid           => 'Choose whether pulling is on or off.',
            self::PullIntervalInvalid          => 'The pull interval must be a whole number of minutes from 60 to 525,600.',
            self::ScanIntervalInvalid          => 'The scan interval must be a whole number of minutes from 1 to 525,600.',
            self::RequestsPerRunInvalid        => 'Model requests per run must be a whole number from 0 to 1,000,000.',
            self::RequestsPerDayInvalid        => 'Model requests per day must be a whole number from 0 to 1,000,000.',
            self::LocationInvalid              => 'Enter the full path of a directory, starting with a slash, with no single-dot or double-dot parts and no control characters, at most 4,096 bytes.',
            self::LocationListed               => 'That location is already in the list.',
            self::TooManyLocations             => 'At most 100 allowed locations can be saved on this node.',
            self::ConfirmWholeDisk             => 'This location is the root directory, so it allows the whole disk. Confirm to save it.',
            self::ConfiguredLocationsUnsavable => 'A location in the node\'s configuration cannot be saved here. The node owner must correct the node\'s configuration first.',
            self::LocationNotListed            => 'That location is no longer in the list.',
        };
    }

    /** @return array{reason: string, message: string} the API's 422 body */
    public function body(): array
    {
        return ['reason' => $this->value, 'message' => $this->message()];
    }
}
