<?php

return [
    // Colon-separated list of directories the node may scan (U3). Resolved
    // with realpath by AllowedRoots; empty means nothing is allowed.
    'allowed_roots' => env('PROJECT_PORTFOLIO_ALLOWED_ROOTS', ''),

    // The scan cadence (minutes) and the per-run budget (seconds).
    'scan_interval_minutes' => env('PROJECT_PORTFOLIO_SCAN_INTERVAL_MINUTES', 15),
    'run_seconds' => 45,
    'check_seconds' => 20,
    'git_timeout_seconds' => 10,

    // The claim window (seconds) a check holds a location, and the mutex
    // window (minutes) that keeps one run and one check from overlapping.
    'claim_seconds' => 60,
    'scan_mutex_minutes' => 2,

    // Bounds on what a single check may read.
    'file_cap' => 5000,
    'manifest_max_bytes' => 262144,

    // The git binary the checks invoke.
    'git_binary' => env('PROJECT_PORTFOLIO_GIT_BINARY', 'git'),
];
