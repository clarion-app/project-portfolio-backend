<?php

namespace ClarionApp\ProjectPortfolio\Settings;

/**
 * Where a node setting's value in effect comes from: saved on the Settings
 * screen, or the node's configuration (an environment value or the
 * built-in default).
 */
enum SettingSource: string
{
    case Settings = 'settings';
    case Configuration = 'configuration';
}
