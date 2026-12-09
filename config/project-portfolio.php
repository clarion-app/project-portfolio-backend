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

    // Project descriptions. The most description requests one run may send
    // and the most the node may send in any rolling 24 hours (each an
    // integer >= 0; 0 sends none).
    'describe_per_run_limit' => env('PROJECT_PORTFOLIO_DESCRIBE_PER_RUN', 20),
    'describe_daily_limit' => env('PROJECT_PORTFOLIO_DESCRIBE_PER_DAY', 200),

    // The describe sweep's mutex window (minutes).
    'describe_mutex_minutes' => 2,

    // The leading part of a README that is read (bytes, at least 1,024).
    'readme_max_bytes' => 65536,

    // A queued description job not started within this many seconds counts
    // as lost (at least 60).
    'queued_pending_seconds' => 900,
];
