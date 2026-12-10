<?php

return [
    // Colon-separated list of directories the node may scan. Resolved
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

    // Git pull. The node switch (anything not false-like is on) and the
    // interval in minutes (values below 60 are used as 60).
    'pull_enabled' => env('PROJECT_PORTFOLIO_PULL_ENABLED', true),
    'pull_interval_minutes' => env('PROJECT_PORTFOLIO_PULL_INTERVAL_MINUTES', 60),

    // Time limits (seconds): the fetch and the update, every process up
    // to and including the update (at least fetch + update), the
    // consistency check after an update that did not complete (at least
    // 1), and the pull lease (at least pull_seconds + 40, so it outlives
    // the job's own timeout of pull_seconds + 30).
    'pull_fetch_seconds' => 40,
    'pull_update_seconds' => 15,
    'pull_seconds' => 55,
    'pull_consistency_seconds' => 10,
    'pull_claim_seconds' => 120,

    // A queued pull not started within this many seconds counts as lost
    // (at least 60).
    'pull_queued_pending_seconds' => 180,

    // At most this many pulls queued by one sweep, and at most this many
    // queued or running at once on the node.
    'pull_per_run' => 20,
    'pull_in_flight' => 6,

    // The pull sweep's mutex window (minutes) and the longest back-off
    // wait (minutes).
    'pull_mutex_minutes' => 2,
    'pull_backoff_cap_minutes' => 1440,

    // The programs a pull starts, resolved like git_binary.
    'ssh_binary' => env('PROJECT_PORTFOLIO_SSH_BINARY', 'ssh'),
    'timeout_binary' => 'timeout',
    'setsid_binary' => 'setsid',

    // Whether a pull passes the worker's ssh agent socket (SSH_AUTH_SOCK)
    // to ssh.
    'pull_use_ssh_agent' => env('PROJECT_PORTFOLIO_PULL_USE_SSH_AGENT', true),

    // The account home whose git credential helpers and ssh setup a pull
    // uses. null = the worker account's own home. Tests set a temporary
    // home.
    'pull_home' => null,

    // Tests only: the agent socket passed instead of the worker's own
    // when pull_use_ssh_agent is on. null in production.
    'pull_ssh_auth_sock_override' => null,
];
