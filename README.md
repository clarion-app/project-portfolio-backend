# project-portfolio-backend

The backend of `@clarion-app/project-portfolio`. You add directories on a Clarion node as projects. The node checks each one on a schedule and stores a short set of facts about it, which the Portfolio and Project screens in `project-portfolio-frontend` show:

- whether it is a git repository or a plain directory;
- for a git repository: its branch, its last commit and the commit counts for the last 7 and 30 days;
- whether it has uncommitted changes;
- its languages and manifests (`composer.json`, `package.json` and so on);
- when it last changed.

Checks only read: nothing on disk is written by a check, a description or a change note.

The node also pulls each git project from its upstream, fast-forward only, about once an hour. Pulling is the one part of the package that writes to a project and the one part that contacts a remote. It is on by default, and it needs setup on the node first (write access and non-interactive credentials for the queue worker's account). See [Pulling](#pulling).

Each project can also get a short description, about 80 words, written by a language model that you choose for the node. See [Project descriptions](#project-descriptions). The same model writes dated change notes: one to three sentences saying what changed in a project since its last note, at most one an hour. See [Change notes](#change-notes).

## Configuration

Six of these variables are only **defaults for the Settings screen** (marked *screen* below): a value saved for the node on **Project Portfolio → Settings → Node settings** takes their place, one setting at a time. See [Node settings](#node-settings). The node never needs them; a fresh node can be set up entirely on the screen.

| Variable | Default | Meaning |
|---|---|---|
| `PROJECT_PORTFOLIO_ALLOWED_ROOTS` | empty | *Screen: Allowed locations.* A `:`-separated list of directories that projects may live under. Each entry is resolved with `realpath`. While no allowed location exists as a directory, nothing can be added on this node. |
| `PROJECT_PORTFOLIO_SCAN_INTERVAL_MINUTES` | `15` | *Screen: a whole number from 1 to 525,600.* How often each project is checked. |
| `PROJECT_PORTFOLIO_GIT_BINARY` | `git` | The git program used by the checks. |
| `PROJECT_PORTFOLIO_DESCRIBE_PER_RUN` | `20` | *Screen ("Model requests per run"): a whole number from 0 to 1,000,000.* The most model requests one run may send, descriptions and change notes together. A run starts at most once a minute. |
| `PROJECT_PORTFOLIO_DESCRIBE_PER_DAY` | `200` | *Screen ("Model requests per day"): a whole number from 0 to 1,000,000.* The most model requests the node may send in any rolling 24 hours, descriptions and change notes together. |
| `PROJECT_PORTFOLIO_PULL_ENABLED` | on | *Screen: on or off.* Pulling on this node. Only `false`, `0`, `off` or `no` (any case) turn it off; anything else, unset included, leaves it on. |
| `PROJECT_PORTFOLIO_PULL_INTERVAL_MINUTES` | `60` | *Screen: a whole number from 60 to 525,600.* The shortest time between two scheduled pulls of one project. Values below 60 are used as 60. |
| `PROJECT_PORTFOLIO_PULL_USE_SSH_AGENT` | on | Whether pulls pass the queue worker's `SSH_AUTH_SOCK` to ssh. Off removes it. Read like the switch above. |
| `PROJECT_PORTFOLIO_SSH_BINARY` | `ssh` | The ssh program pulls start: a path, or a name looked up in the absolute entries of the worker's `PATH`. |

The two limits kept their names when change notes were added, so existing configuration still applies; they now count both kinds of request. Both must be whole numbers of at least 0; anything else stops the application from booting with a message naming the key. `0` in either turns descriptions and change notes off on the node. The pull interval must be a whole number of at least 1, or the application does not boot. These start-up checks apply to the environment values only, whatever is saved on the screen: a saved value never stops the application from booting, and an invalid environment value still does. After changing an environment value, run `php artisan config:clear` (or `config:cache`) as before. A value saved on the screen needs neither, nor a `queue:restart`: every sweep, job, action and screen reads the settings in effect afresh, so a save applies by the next scheduled run.

**Requirements:**

- `clarion-app/llm-client` (the assistant), a Composer dependency, with its own migrations run on the node: descriptions and change notes are sent through it. When the assistant is not available on a node, its facts are still checked, but descriptions, change notes and the analysis model setting are unavailable there.
- git 2.45 or newer. It refuses lazy fetches in partial clones; older versions still block every network transport.
- For pulling: GNU `timeout`, util-linux `setsid` (with `--wait`) and, for ssh remotes, OpenSSH `ssh`. Without one of them a pull answers `git_missing` and changes nothing; checks are not affected.
- The operating system account that runs the scheduler and the queue worker needs **read** access to every project. Checks want no write access. Pulling does, for the **queue worker's** account only; see [Setting up a node for pulling](#setting-up-a-node-for-pulling). Without it a project's pulls answer `not_writable` and its checks go on as before.
- The add request checks readability under the web server's account. That check is only advisory: when the background account cannot read the directory, the first check shows the project's `unreadable` error.
- Do not put allowed locations on network mounts that can hang. A check that hangs is stopped at its time limit, but it holds up that minute's run.

**Deployment:** run the migration on every node before adding projects on any of them. The project record is shared between nodes through the MultiChain bridge.

**Upgrading to descriptions:** run the package migration on **every** node of the network before deploying the new code to **any** of them. The upgrade adds four columns to the shared project record (`description`, `description_at`, `description_model`, `description_fingerprint`), and every save after the upgrade publishes them. A node that has not run the migration cannot apply those items: it stops on the unknown column until it is migrated.

**Upgrading to change notes:** again, run the package migration on **every** node before deploying the new code to **any** of them. The migration (`2026_12_10_000001_add_change_notes`) adds one shared table, `project_portfolio_change_notes`, whose rows are published to the other nodes; a node without that table cannot apply them. It also adds per-node state (see [Per-node tables](#per-node-tables)). It is additive: running it twice changes nothing, and no existing column changes.

Upgrading causes no burst of requests. Each existing project gets its starting point from its next check, silently: no note is written for its past history, and nothing is sent until the project changes after that check.

**Upgrading to pulling:** run the package migration on **every** node before deploying the new code to **any** of them, as for the earlier upgrades. The migration (`2026_12_11_000001_add_git_pull`) adds 21 columns and an index to `project_portfolio_locations`, all of them per-node state that is never shared; no shared table or column changes. It is additive: running it twice changes nothing. Every existing git project starts with pulling **on**, so set up the worker's account (below), or set `PROJECT_PORTFOLIO_PULL_ENABLED=false`, before deploying. The first pulls are spread over the first interval (an hour by default), not all at once.

**Upgrading to node settings:** run the package migration on **this** node before deploying the new code to it, then `php artisan queue:restart`. The migration (`2026_12_12_000001_add_node_settings`) adds one per-node table, `project_portfolio_node_settings`, that is never shared, so nodes can be upgraded in any order. It is additive: running it twice changes nothing. No `llm-client:reindex` is needed (the assistant is offered nothing new). With nothing saved, every setting keeps its environment value or default and the node decides exactly as before, with one difference: a shortened environment scan or pull interval now applies, after the restart, to projects already scheduled at once (each is due no later than its last check, or the start of its last pull attempt, plus the interval in effect), where before they waited out their old schedule. The node switch `pull_enabled` on the Settings screen (pulling for the whole node) and the per-project `pull_enabled` on the Project screen are different switches; a project is pulled only while both are on.

## Node settings

**Project Portfolio → Settings** (`/clarion-app/project-portfolio/settings`) has a **Node settings** section below the analysis model, with three parts: **Allowed locations**, **Pulling** (the node switch and the pull interval) and **Checks and model requests** (the scan interval and the two model request limits). They belong to the node, not to a user: any signed-in user of the node sees and changes the node's one set, and each node keeps its own (the table `project_portfolio_node_settings` is never shared).

**Which value is in effect.** For each of the six, separately: the value saved on the screen when there is one, else the environment value, else the built-in default (no allowed location, pulling on, 60, 15, 20, 200). The screen shows each value in effect with its source, "Set on this screen" or "From the node's configuration". **Reset** next to a saved setting clears it, and the environment value or default applies again. A saved value changed outside Clarion so that it breaks its rule is ignored, as if not saved, and left as it is. Every sweep, job, action and screen reads the values in effect afresh, so a save or reset applies by the next scheduled run, with no restart and no `config:clear`. A shortened scan or pull interval also applies to projects already scheduled: each is due no later than its last check, or the start of its last pull attempt, plus the interval in effect (after pull failures, plus the back-off under that interval). A lengthened one applies from each project's next check or pull.

**Rules.** Pull interval 60 to 525,600 minutes; scan interval 1 to 525,600; model requests per run and per day 0 to 1,000,000 (`0` turns descriptions and change notes off). A value outside its rule, a fraction, a sign or anything that is not a whole number is refused with that setting's sentence and nothing changes. The environment start-up checks (see [Configuration](#configuration)) are unchanged and read only the environment: a saved value never stops the application from booting, and it does not excuse an invalid environment value.

**Allowed locations** are added and removed one at a time:

- **The first change copies the configured list.** While the list comes from `PROJECT_PORTFOLIO_ALLOWED_ROOTS`, the first add or remove saves the configured entries as they are read today (split on `:`, trimmed, relative and empty entries dropped; runs of `/` collapsed, a trailing `/` and duplicates dropped) with that one change applied, so no configured location is lost. From then on the environment value is ignored for locations until **Reset**. When a configured entry cannot be saved (more than 100 entries, or one longer than 4,096 bytes, not valid UTF-8 or holding a control character), the first change is refused with `configured_locations_unsavable`; correct the configuration first.
- **A typed location** is trimmed of surrounding spaces, runs of `/` are collapsed and a trailing `/` is dropped. It must then begin with `/`, be valid UTF-8 without control characters, have no `.` or `..` part, be at most 4,096 bytes and not be listed already. At most 100 can be saved.
- **Not found is accepted.** A location that does not exist yet, or is not a directory, is saved and shown as "Not found on this node" or "Not a directory on this node". It allows nothing until it exists as a directory, then allows the paths beneath it with no further step. Projects can be added only while at least one allowed location exists as a directory. Containment is decided exactly as before: resolved with `realpath` when used, the path equal to or beneath it, through a symlinked location, never by a shared name prefix.
- **The whole disk needs confirming.** `/`, or a location that resolves to `/`, is refused with `confirm_whole_disk` until it is sent again with `confirm_whole_disk: true`; the screen asks "Allow the whole disk?" first.
- **Removal shows its count first.** Before removing, the screen shows how many of this node's projects (every user's, paused ones included) lie under that location and under no other one left in the list. Removing changes no project: those projects keep their records and their next check answers `outside_allowed`. Removing the last location leaves an empty saved list (nothing allowed) until Reset.
- Each location is identified in the API by `key`, the sha256 of the entry, so no path travels in a URL. Two adds or removes at the same moment both apply.

**Without a node id** the screen shows the values from configuration with the setup sentence, and every change answers `422 node_not_configured`.

**Refusals** are `422 { "reason", "message" }`:

| Reason | Sentence |
|---|---|
| `node_not_configured` | This node has no node id yet, so its portfolio settings cannot be changed here. The node owner must finish the node's setup. |
| `pull_enabled_invalid` | Choose whether pulling is on or off. |
| `pull_interval_invalid` | The pull interval must be a whole number of minutes from 60 to 525,600. |
| `scan_interval_invalid` | The scan interval must be a whole number of minutes from 1 to 525,600. |
| `requests_per_run_invalid` | Model requests per run must be a whole number from 0 to 1,000,000. |
| `requests_per_day_invalid` | Model requests per day must be a whole number from 0 to 1,000,000. |
| `location_invalid` | Enter the full path of a directory, starting with a slash, with no single-dot or double-dot parts and no control characters, at most 4,096 bytes. |
| `location_listed` | That location is already in the list. |
| `too_many_locations` | At most 100 allowed locations can be saved on this node. |
| `confirm_whole_disk` | This location is the root directory, so it allows the whole disk. Confirm to save it. |
| `configured_locations_unsavable` | A location in the node's configuration cannot be saved here. The node owner must correct the node's configuration first. |
| `location_not_listed` | That location is no longer in the list. |

A setting name the API does not know answers `404` (`405` for `PUT settings/node/allowed_locations`, and for `PUT` or `DELETE settings/node/allowed-locations`).

**Sentences that changed with node settings** (codes unchanged):

| Code | Sentence |
|---|---|
| `no_allowed_locations` (add, move) | No allowed location on this node exists yet. Add one under Allowed locations on the Portfolio settings screen before adding projects. |
| `outside_allowed` (add, move) | That path lies outside the locations this node allows. They are listed under Allowed locations on the Portfolio settings screen. |
| `off_node` pull state, `409 pulling_off_node` | Pulling is turned off on this node. It can be turned on under Pulling on the Portfolio settings screen. |

The two `limits_zero` sentences are in the Summary pending tables below. The analysis model section's limits line now says the limits "are changed under Node settings below".

The git and ssh programs and the ssh agent switch stay environment-only and are not on the screen. None of the six node settings operations is offered to the assistant (see [What the assistant may do](#what-the-assistant-may-do)).

## How checks run

`project-portfolio:scan` is scheduled every minute. It runs in the background without overlapping, and each run stops after 45 seconds:

1. It claims the projects that are due on this node.
2. It checks each one: at most 20 seconds per project and 10 seconds per git command.
3. It writes the result only if the claim still holds.

Adding, moving, **Check now** and **Resume** each queue a `CheckProjectJob` straight away.

**What a check will not do:**

- **Run arbitrary git commands.** Git runs only through `Git\GitRunner`, which has a fixed list of read-only commands and a replaced environment (temporary `HOME`, no system or global config). It uses no network (`protocol.allow=never`, `GIT_NO_LAZY_FETCH=1`) and has no hooks, filters, pager or editor.
- **Trust a repository's own configuration.** A repository whose configuration names a program is refused with `git_unsafe_config`.
- **Follow a repository outside the allowed roots.** A repository whose git directory, common directory or object alternates lie outside the roots is refused with `git_outside_allowed`.
- **Read secret files.** Only known manifests are opened, and only up to 256 KiB. Files that hold secrets (`.env`, keys and so on) are never read.
- **Look into nested repositories or discover directories.** Only directories that you added are checked.
- **Show raw errors.** An error is a fixed code and sentence, never git's or PHP's output.

**Sharing changes:**

- Changes to commits and branches are shared with other nodes straight away.
- Changes only to uncommitted work, and changes in plain directories, are shared at most once an hour per project. A change that is undone within the hour is never shared.
- While pulling is on for the node, a change only to how far the branch is ahead of or behind its upstream (a fetch moved the tracking branch, the branch itself did not move) is also shared at most once an hour. With pulling off for the node, it is shared straight away, as before.

## Moving a project

A project is held by one node at a time. On another node, its directory is shown as "on another node" and cannot be checked from there.

**Move here,** on the node that should hold it, claims the project for that node at the path you give and queues a check. The holder claim is (`holder_epoch`, node id), and the higher claim wins.

On the old node, the next sweep sees that the record names another holder with a higher claim and drops its own location row. The old node is never contacted and nothing on disk is touched. Move here on the holding node itself points the project at a different directory, for example after the folder was renamed.

**Limits of the shared record.** These cases are self-correcting:

- **A check that was already running on the old node finishes after the move.** It can publish the old node's facts with the old claim. The new holder sees its own claim as stale and reasserts it at its next sweep (within a minute plus replication lag), then checks again.
- **Two moves to different nodes at once.** The higher claim wins everywhere, and the losing node drops its row.
- **A removal that races the holder's check.** It can briefly bring the project back. Remove it again.

One case is not self-correcting but harmless: **Remove** and **Move here** for the same project pressed at the same moment on a node that does not yet have a row for it. MariaDB can then pick the removal as a deadlock victim, and the removal answers 500. Nothing is left half done; press Remove again. (The move side retries such a conflict up to three times and no longer fails this way.)

For change notes after a move, see [Moves, pauses and removals](#moves-pauses-and-removals).

## Project descriptions

The node that holds a project can ask a language model for a short description of it: one paragraph of plain prose, about 80 words, saying what the project is and what state it appears to be in. The description is part of the shared project record, so every node shows it. Languages, branches, dates and activity are left out of it because the facts already show them.

### Setting up

1. **Register a model server in the assistant.** On the node, open the assistant's model server settings, add the server (for example a hosted OpenAI-compatible server: its address and key) and refresh its model list. This is a setup step on the node; the portfolio cannot register servers.
2. **Choose the analysis model.** Open **Project Portfolio → Settings** (`/clarion-app/project-portfolio/settings`), choose a model server and one of its listed models, and press **Save**. The choice belongs to the node, not to a user: any signed-in user of the node can change or clear it, and other nodes keep their own (unset until chosen there).
3. **Test it.** **Test** sends one short request to the chosen server and model in the background. The screen shows "Testing…" and then "The model answered. This choice works." or the assistant's failure sentence, which never contains the server's address or key. Each user sees their own latest Test.

The choice is refused with a fixed sentence when the assistant is not installed, the node has no node id yet, the server is unknown, the model name is longer than 255 characters, or the model is not in the server's refreshed list.

Choose only servers you trust. The project's material is sent to the chosen server and to no other. But if that server answers with a redirect, the assistant follows it exactly as it does for conversations: a 302 is followed as a GET without the request body, while a 307 or 308 sends the request, material included, again to the address the server named.

### When descriptions are written

`project-portfolio:describe` is scheduled every minute. It only decides and queues; it reads no project and calls no model. When the node has a ready model and something to describe, it starts a run. The run is a chain of `DescribeProjectJob`s, one model request each, one after another, at most the node's model requests per run (Settings screen, else `PROJECT_PORTFOLIO_DESCRIBE_PER_RUN`) of them. A new run starts only after the previous one has ended.

A project held by this node is described when:

- it has been checked successfully at least once, is not paused and is not missing;
- its README or manifests differ from the ones its current description was written from (or it has no description yet);
- its last description is at least an hour old (a project gets at most one new description an hour);
- its last attempt did not fail since its last successful check (a failed project is tried again after its next check).

Projects without a description come first, then those not tried for the longest time.

Only the README and the manifests decide whether a project has changed: commits, other files and top-level names alone do not ask for a new description. Only the leading 64 KiB of the README is compared, and a manifest larger than 256 KiB is neither compared nor sent.

### What is sent

Each request is sent as the project's owner, through the assistant, to exactly the chosen server and model, with no tools and no retry on another server. It carries fixed instructions that say the material is untrusted data, and then:

- the README: the first of `README.md`, `README.markdown`, `README.rst`, `README.txt`, `README.adoc`, `README.org` or `README` at the top level (any case), its leading 64 KiB;
- the manifests at the top level: `composer.json`, `package.json`, `pyproject.toml`, `Cargo.toml`, `go.mod`, each at most 256 KiB;
- the top-level file and directory names (at most 200);
- for a git repository, the last 20 commit subjects.

Each part is placed between markers carrying a random code, so the material cannot close its part early. Invalid UTF-8 is replaced and control characters are removed.

**Never sent:** the project's path or name, other files, file contents other than the README and manifests, ignored files, anything matching the secret patterns (`.env`, keys and so on), links, and the computed facts. The material is read under the same rules as a check (fixed read-only git commands, at most 20 seconds) and is never stored: not in a table, a queued job or a log line.

**Size.** A request is kept within an estimated 16,000 tokens. The estimate is one token per two bytes of UTF-8. That over-estimates English and code, but can under-estimate text dense in CJK characters or emoji, so such a request can be larger than the estimate. When the material does not fit, the README is cut first (from its end, with a last line `[README cut]`), then the manifests, the last first, then the names, then the oldest subjects.

**The answer** is kept as plain text: `<think>`, `<thinking>` and `<reasoning>` blocks are removed, whitespace is joined into single spaces and the result is cut to 1,000 characters. An answer with nothing left is a failure ("The model's answer had no usable text.").

### Limits and failures

Descriptions and change notes share these limits, the back-off and the one-request-at-a-time rule (see [Change notes](#change-notes)). Every attempt that may have reached the server counts towards the node's model requests per day (Settings screen, else `PROJECT_PORTFOLIO_DESCRIBE_PER_DAY`), including one that failed because the server could not be reached, timed out or answered with an error. Requests refused before sending (a spending limit or an invalid request) do not count.

- **Server failure** (unreachable, timed out, an error answer): the run ends and the node pauses all model requests, descriptions and change notes, for one scan interval (the one in effect: Settings screen, else `PROJECT_PORTFOLIO_SCAN_INTERVAL_MINUTES`). A server that is down therefore uses at most one request of the daily limit per scan interval. The project shows the assistant's failure sentence and is tried again after its next check.
- **Server removed** from the assistant: the run ends and nothing more is sent until another server is chosen.
- **Spending limit or invalid request** for an owner: that owner's projects are skipped for the rest of the run.
- **No usable text:** the project is marked failed; the run continues.
- **Facts are never held up.** Checks run in their own scheduled command, whatever the model does.

One request may take as long as the assistant's slowest provider time limit (at least 240 seconds) plus 60 seconds. A description written while the project was paused, missing, moved or removed, or after a newer description was saved, is set aside.

### Usage, runs and the assistant

Each request, Tests included, is recorded by the assistant as a run started by the system, with no conversation: a description for the project's owner, a Test for the user who pressed it. An answered request records its usage under source `project-portfolio`, with the server and the model, so it appears in the assistant's usage and cost views and counts against its spending limits. A failed request is a failed run with no usage.

### Summary pending

A project shows **Summary pending** while it needs a description. On the node that holds it, the reason is the first of these that applies:

| Code | Sentence |
|---|---|
| `assistant_unavailable` | The assistant is not installed on this node, so descriptions cannot be written here. |
| `no_model` | No analysis model is chosen on this node. Choose one in the portfolio's Settings. |
| `server_gone` | The chosen model server no longer exists on this node. Choose another in the portfolio's Settings. |
| `limits_zero` | Descriptions are turned off on this node because a model request limit is 0. The limits are on the Portfolio settings screen. |
| `in_progress` | A description is being written now. |
| `last_failed` | The sentence of the last failure. |
| `server_backoff` | The chosen model server failed recently. Descriptions resume after a short pause. |
| `once_an_hour` | A project gets at most one new description an hour. (With `eligible_at`.) |
| `daily_limit` | This node has made its daily number of model requests. Descriptions continue as the count drops. |
| `waiting` | Waiting for its turn. Model requests are made one at a time, a limited number each minute. |

The `daily_limit` and `waiting` sentences said "description requests" and "Descriptions are written one at a time" before change notes were added; they now say "model requests", because the count and the queue cover both kinds.

Summary pending also covers an owed change note; see [Summary pending for change notes](#summary-pending-for-change-notes).

On other nodes a project without a description shows Summary pending with no reason. Nothing stores "pending": it is worked out each time a project is read.

### Per-node tables

`project_portfolio_settings`, `project_portfolio_node_settings`, `project_portfolio_describe_lanes`, `project_portfolio_description_requests`, `project_portfolio_model_tests` and `project_portfolio_note_listings` stay on the node; no MultiChain stream is created for them. So do the change-note columns of `project_portfolio_locations` (the starting point, what the last check saw, the hour anchor after a move and the attempt bookkeeping). The request count keeps 48 hours of rows, of both kinds, and prunes older ones. The only shared table change notes add is `project_portfolio_change_notes`.

**A known, self-correcting case.** An old holder can publish a stale copy of the whole project record, which puts an older description back on the other nodes. Whether a description is needed and when the next one is due are both read from the shared record, so the holder sees the project as needing a description and writes it again: one extra request, never a loop.

## Change notes

A change note is one to three sentences of plain text saying what changed in a project during a period, for example "Three commits tightened the scan's time limit and added tests for rewritten history." Each note keeps the time it was written, the period it covers (from the previous starting point to the moment its material was read), the model that wrote it and the kind of change: `commits`, `branch_switched`, `history_rewritten`, `uncommitted` (a repository) or `files` (a plain directory). Notes are part of the owner's shared data, so every node of the owner shows them; only the node that holds the project writes them. A note is never edited after it is written.

Notes use the analysis model chosen in **Settings** (see [Setting up](#setting-up)); there is nothing more to configure.

### When a note is owed

Each project held by this node has a **starting point**: the state its last note was written from. Each successful check compares what it sees with the starting point. The check decides this from the git status it already runs: it starts no extra git process and opens no file.

- **A git repository** has changed when it points at another commit, is on another branch (or became detached), or has different uncommitted files (a file name added or gone, or a file that was modified is now deleted, and so on). A further edit to a file that was already uncommitted is not a change.
- **A plain directory** has changed when a file was added or removed, or differs in size or modification time. Touching a file counts.
- **Possibly secret or vendored files never produce a note on their own.** Names matching the secret patterns (`.env*`, `*.pem`, `*.key`, `*.pfx`, `id_*`, `credentials*`) and anything inside a `vendor`, `node_modules` or `.git` directory are left out of the comparison; a request at most says how many were left out.
- Nothing else is a change. A project nobody touches gets no notes and costs no requests.

The starting point is set **silently**, with no note and no request, when a project is first checked after being added, after the upgrade, after a move to this node, and when it changes between git repository and plain directory. A newly added project with years of history therefore gets no note until it changes.

### At most one an hour, nothing lost

- A project gets at most one note in any 60 minutes, measured from the time the previous note was written, whichever node wrote it. Changes made in the meantime wait and are covered together by the next note: three commits in 40 minutes give one note.
- A note covers everything since the starting point, and only a written note moves the starting point. When a request fails, the model server is down for hours, the daily limit is reached or no model is chosen, nothing is lost: the next note covers the whole period since the last one.
- A failed attempt is tried again after the project's next check.
- A change is noted at the earliest one scan interval (the one in effect) plus about a minute after it was made, later when the hour since the previous note has not passed.
- A note is never dated before the previous one, even if the clock moved backwards.

### How notes are written

Notes are a second kind of work in the same runs as descriptions: the same `project-portfolio:describe` sweep starts a run when either kind has work, the same `DescribeProjectJob` sends each request, and one request at a time is made per node. Both kinds share the per-run and daily limits and the back-off after a server failure. The order: a description of a never-described project first, then work never tried before work tried least recently, then work waiting longest.

The material is read when the request is made, under the same rules as a check (fixed read-only git commands, the allowed roots, at most 20 seconds), and is never stored: not in a table, a queued job or a log line. A project paused, missing, moved away or removed while its request runs has the answer set aside.

### What is sent

Each request is sent as the project's owner, through the assistant, to exactly the chosen server and model, with no tools and no retry on another server. It carries fixed instructions that say the project name, branch names, commit subjects and file names are untrusted data, then sections between markers carrying a random code:

- the project's name and kind (the name may equal the directory's name, because adding uses it by default; the path is never sent);
- the period, in UTC;
- the branch, the previous branch when it differs, and a statement when history was rewritten or the branch was switched;
- the commit subjects of the period, newest first (at most 200, each at most 200 characters); when the earlier commit no longer exists or the range cannot be told, the 20 newest;
- for a repository, line counts per file (`+added -removed path`, or `binary path`), the 500 largest, with totals over every file; at most 50,000 files are read;
- for a repository, the uncommitted file names (`new`, `modified`, `deleted`), at most 500, and how many were uncommitted at the last note;
- for a plain directory, the files `added`, `modified` or `removed` since the starting point, the 500 largest changes. When a listing reached the scan's 5,000-file limit, the request says "The comparison was limited to the first 5,000 files."

Every left-out item is counted in the text. When the commit count or the line counts cannot be read in time, the note is still written, and the request says they were not available.

**Never sent:** file contents, diff bodies, the directory's path, other facts, node or user ids, and secret-pattern or vendored names (counted only).

**Size.** A request is kept within an estimated 16,000 tokens, estimated as for descriptions. When the material does not fit, commit subjects, file changes and uncommitted names get 40, 40 and 20 percent of the room (a part that needs less hands the rest on), keeping the newest subjects, the largest file changes and the first names by sort order.

**The answer** is cleaned as a description's is and cut to 600 characters. An answer with nothing left is a failure ("The model's answer had no usable text.").

**Usage.** Each note request is a run started by the system for the project's owner, with no conversation. An answered request records its usage under source `project-portfolio`, with the server and the model, so it appears in the assistant's usage and cost views and counts against the owner's spending limits.

### Failures

A note's failures are handled exactly as a description's: a server failure ends the run and backs the node off for one scan interval, a removed server ends the run, a spending limit or invalid request skips the owner, and requests refused before sending do not count. The project shows the failure sentence, which is the assistant's fixed sentence or one of these:

- "The model's answer had no usable text."
- "The change note could not be saved." (for example, its publish failed)
- "The project directory could not be found."
- the check's own sentence when the material could not be read (for example, a git command that timed out).

None contains a server's text, address or key.

### Summary pending for change notes

On the node that holds it, a project also shows **Summary pending** while a change note is owed and the hour since the previous note has passed. A project waiting only for the hour, or paused, or missing, does not show it for a note. When both a description and a note are pending, the reason with the higher place in the table above is shown (the description's on a tie). The note reasons:

| Code | Sentence |
|---|---|
| `assistant_unavailable` | The assistant is not installed on this node, so change notes cannot be written here. |
| `no_model` | No analysis model is chosen on this node. Choose one in the portfolio's Settings. |
| `server_gone` | The chosen model server no longer exists on this node. Choose another in the portfolio's Settings. |
| `limits_zero` | Model work is turned off on this node because a model request limit is 0. The limits are on the Portfolio settings screen. |
| `in_progress` | A change note is being written now. |
| `last_failed` | The sentence of the last failure. |
| `server_backoff` | The chosen model server failed recently. Change notes resume after a short pause. |
| `daily_limit` | This node has made its daily number of model requests. Change notes continue as the count drops. |
| `waiting` | Waiting for its turn. Model requests are made one at a time, a limited number each minute. |

### Moves, pauses and removals

- **Paused or missing:** no note is requested. When the project is resumed or comes back, the next note covers the whole time since the last one.
- **Removed:** its notes are hidden at once on every node that has received the removal, and each node then marks them deleted locally (up to 500 a minute, nothing published).
- **Moved:** the notes stay. The new holder sets a new starting point at its first check, without a note, and writes no note within 60 minutes of that first check. Changes the old holder saw but had not yet noted are not carried over. Because every note the old holder wrote before the move is older than the new holder's first check, a note that has not yet reached the new holder cannot be followed by a second within the hour.
- **The case left:** an old holder that was out of contact when the project moved, and has not yet received the move, still thinks it holds the project. It can write one note in the same hour as the new holder's. Once it receives the move, it sets aside any answer and drops its row.

**A plain directory too large to compare.** The starting listing of a plain directory is kept on the node (`project_portfolio_note_listings`), compressed. A directory whose listing exceeds 8 MiB encoded (possible only with very long, deeply nested paths) gets no notes; its facts are still checked and shared as usual.

## Pulling

The node that holds a git project fetches the current branch's upstream and, when the branch is simply behind it, fast-forwards the branch to the fetched commit. That is all a pull does.

**What a pull is not.** It never creates a merge commit, rebases, resets, stashes, checks out another branch, pushes, fetches tags, prunes, updates submodules or runs Git LFS. When the branch has local commits the upstream lacks, it stops and says so; when uncommitted work is in the way, it stops and names the files. It fetches exactly one branch, by remote name, into that branch's tracking ref (`git fetch --porcelain --verbose --no-tags --refmap= +<upstream>:<tracking ref>`, with no prune and no `FETCH_HEAD`), and the only command that changes the work tree is `git merge --ff-only <fetched commit>`. Every reason not to update is decided by read-only checks before the update starts. Plain directories are never pulled.

Pulling is the only part of the package that writes to a project and the only part that contacts a remote. Checks, descriptions and change notes still only read and still use no network.

### Switches and timing

- **On by default** for every git project held by the node. Each project has its own switch on its Project screen ("Pull updates automatically"), and it is per node: a project moved to another node starts there with pulling on. A move to another directory on the same node keeps the switch.
- **The node switch.** **Pulling** on the Settings screen (or, with nothing saved, `PROJECT_PORTFOLIO_PULL_ENABLED=false`) turns pulling off for the whole node: the sweep queues nothing, a pull already running stops before its update, both pull actions answer `409 pulling_off_node`, and the screen says "Pulling is turned off on this node. It can be turned on under Pulling on the Portfolio settings screen." A save applies by the next sweep with no restart; an environment change needs the config cache cleared. This node switch and each project's own switch are separate; a project is pulled only while both are on.
- **Interval.** A project is pulled at most once every pull interval in effect (the Settings screen's, else `PROJECT_PORTFOLIO_PULL_INTERVAL_MINUTES`; 60 at least), measured from the start of its last attempt. A shortened interval, or a reset after a longer saved one, applies by the next sweep to projects already scheduled; a lengthened one applies from each project's next attempt. A clock moved backwards never shortens a wait.
- **First pulls** (after the upgrade, after adding a project, after a move) get a time spread over one interval by the project id, so a node with many projects does not pull them all in the same minute.
- **Pull now** on the Project screen queues a pull at once, whatever the interval. While a pull of the project is already queued or running it adds nothing. When the project is busy (a check or a description or note request is reading it), the request is kept and the next minute's sweep queues it before any scheduled pull.
- **Not pulled:** a project that is paused, missing, held by another node, switched off, or a plain directory. A pull whose project is paused or switched off while it runs stops before the update (`stopped`); one whose project is moved or removed meanwhile stops and records nothing.

`project-portfolio:pull` is scheduled every minute without overlapping. It only decides and queues: it starts no git and reads no project. It queues at most 20 pulls a run and keeps at most 6 queued or running at once on the node, Pull now requests first, then the projects waiting longest. A queued pull not started within 3 minutes is treated as lost and queued again later.

### Capacity: the default queue

Pulls run as `PullProjectJob`s on the node's **default queue**, with checks, descriptions and change notes; there is no queue of its own to configure. Each pull takes at most 85 seconds (the job's own timeout). So a pull can wait behind a long description or note request, and "Pull now" or "due" means queued within a minute, then run when a worker is free. At most 6 pulls are queued or running at once, so they never fill the queue ahead of other work.

Keep the queue connection's `retry_after` above 85 seconds (Laravel's database queue defaults to 90). A lower value makes the queue deliver a long pull a second time. The second delivery does nothing (each job's token is consumed by its first claim) but leaves a failed-job row. A pull is never retried by the queue: the next interval, or Pull now, tries again.

### Setting up a node for pulling

Pulls run in the **queue worker**, as the queue worker's operating system account, not the web server's and not the scheduler's. On a node where the scheduler and the worker run as different accounts, set up the worker's. That account needs:

1. **Write access** to each project's directory and its `.git` (objects, refs, logs, the index, `HEAD`). It is checked before any fetch; without it the result is `not_writable`. Clarion never changes permissions or owners. Files and objects a pull creates belong to the worker's account.
2. **To own the repository**, in git's sense. git refuses a repository owned by another account ("dubious ownership"), and Clarion does not override that check: the result is `other_owner`. A `safe.directory` entry in the account's git configuration has no effect on pulls, because Clarion does not read that configuration (below); fix the ownership instead.
3. **Non-interactive credentials.** A pull never prompts and never waits for a person: there is no terminal, no askpass program and ssh runs in batch mode.
   - **ssh remotes:** a key the remote accepts that needs no passphrase prompt: a key without a passphrase in the account's `~/.ssh`, or one held by an `ssh-agent` whose `SSH_AUTH_SOCK` is in the **worker's** environment when it starts (for example in its supervisor configuration). `PROJECT_PORTFOLIO_PULL_USE_SSH_AGENT=false` stops pulls using the agent.
   - **Known host keys:** each ssh remote's host key must already be in the account's `~/.ssh/known_hosts`. Clarion never accepts or writes a host key; an unknown one gives `unknown_host_key`. Connect once by hand as that account, or add the key with `ssh-keyscan` after checking it.
   - **https remotes:** a credential helper in the account's **own** git configuration (`~/.config/git/config` or `~/.gitconfig`, includes followed), for example `store`, `cache` or a file- or agent-based helper. Helpers that need a desktop session do **not** work: libsecret, a keyring through Git Credential Manager, or `gh` with a keyring. The worker has no D-Bus or display session, so they fail as `credentials_missing`. Credentials written into the remote's address work too, but stay readable in the repository's config.

**What is honoured from the account, and what is not:**

| From the worker's account | Used by a pull? |
|---|---|
| Its home directory, from its password entry (not the worker's `$HOME`) | Yes, as `HOME`; `XDG_CONFIG_HOME` is always `<home>/.config` |
| Its ssh setup: keys, `~/.ssh/config`, `known_hosts`, its agent (when allowed) | Yes. The pull's own ssh options win over `~/.ssh/config`: `BatchMode=yes`, `StrictHostKeyChecking=yes`, `UpdateHostKeys=no`, no password or keyboard-interactive login, `ConnectTimeout=15`, no forwarding, no local command, no terminal |
| Its git `credential.helper` and `credential.<url>.helper` entries | Yes, exactly those, in config order. They are read with `git config --file … --includes` outside any repository (so an `includeIf "gitdir:…"` does not apply), through the same hardened runner as every pull process, and passed to git in its environment, never on its command line. A value spanning more than one line is dropped |
| Every other setting of its git configuration (`url.*.insteadOf`, aliases, `core.*`, `safe.directory`, …) and the system git configuration | No |
| Its proxy variables (`http_proxy`, `https_proxy`, `HTTPS_PROXY`, `no_proxy`, `NO_PROXY`, `all_proxy`, `ALL_PROXY`) | Yes, passed through |
| The absolute entries of its `PATH` | Yes; relative entries are dropped |
| Any other environment variable, desktop-session ones included | No: the environment is replaced |

Clarion keeps no credential of its own and shows none: no credential is stored, logged or put in a result. git calls the account's helpers as it would for that account's own `git pull`: `get` before a request, `store` after the remote accepted one and `erase` after the remote refused one. So a `store` helper's file may be updated or emptied by a pull, exactly as by the account's own git.

### What a repository can never make run

A project's own configuration, the files it includes, its attributes and its hooks never choose a program a pull runs. Every pull process carries overrides for each setting that can name one, and a repository whose configuration holds a setting no override can beat is refused (`unsafe_config`) before anything is fetched:

- **Overridden on every process:** hooks (`core.hooksPath=/dev/null`), `core.fsmonitor`, `core.sshCommand`, `core.askPass`, `core.alternateRefsCommand`, `diff.external`, automatic `gc` and maintenance, submodule recursion, bundle URIs, signature checks and `merge.autoStash`; every credential helper the repository names is cleared before the account's own are added; every filter driver the repository names (`clean`, `smudge`, `process`) is emptied. The upload program is always `git-upload-pack`, replace objects and lazy fetches are off, and only the https, http, ssh, git and file protocols are allowed.
- **Refused (`unsafe_config`):** remote helpers and `remote.<name>.vcs`, partial clones and promisor remotes, proxies, `http.*` settings, `credential.*` settings other than helpers (the repository's helpers are cleared instead, as above) and config-defined hooks (`hook.*`) in the repository's own configuration.
- **Refused (`unsupported_remote`):** a remote whose effective address (after the repository's own `insteadOf` rewrites) is not `https://`, `http://`, `ssh://`, `git://`, scp-style `host:path`, or an absolute or `file://` path inside the allowed roots. `ext::`, `fd::` and `<helper>::` addresses are refused this way.
- **Refused (`filtered_files`):** an update that changes files which use a content filter, such as Git LFS. The filter is not run.

Each pull process is started as `setsid --wait timeout --kill-after=5 <limit> git …`. `setsid` gives it no controlling terminal, so neither git nor ssh can open `/dev/tty` and prompt, even when the worker was started from a shell.

### Time limits

| Limit | Seconds |
|---|---|
| The fetch | 40 |
| The fast-forward | 15 |
| Everything up to and including the fast-forward | 55 |
| Each local git read | 10 |
| The consistency check after an update that did not finish | 10 |
| The job (the worker kills it after this) | 85 |

`timeout` stops the whole process group, so `git-remote-http`, `ssh` and `git-upload-pack` stop with git. An http transfer slower than 1,000 bytes a second for 20 seconds is also stopped. These limits live in `config/project-portfolio.php`, not in the environment; the application does not boot when they contradict each other (the fetch and the fast-forward must fit in the 55 seconds, and the pull lease of 120 seconds must outlast the job by at least 10).

### Results

The Project screen shows the last result's sentence and time. Each result is a fixed code with a fixed sentence; no sentence names a path, an address, a node or a user. Only `fetch_failed` and `update_failed` add one line of git's own text, after lines naming keys or tokens are dropped and user names, passwords and query strings are removed from addresses, cut to 200 characters.

- **Done:** `pulled` (with the number of commits), `up_to_date`, `ahead` (local commits not pushed; nothing to pull).
- **Needs you:** `diverged`: the branch and its upstream both have commits the other lacks. Clarion only fast-forwards; you merge or rebase. The project shows a **Diverged: needs you** badge.
- **Refused, nothing changed:** `uncommitted_in_way` and `local_file_in_way` (naming up to five files, never one matching the secret patterns), `filtered_files`, `no_upstream`, `no_remote`, `detached`, `unborn`, `operation_in_progress` (a merge, rebase, cherry-pick, revert or bisect), `upstream_gone`, `shallow` (Clarion does not deepen a shallow clone), `directory_missing`, and the check's own `outside_allowed`, `git_outside_allowed` and `relocated`.
- **Setup needed on this node** (the screen says so): `unreadable`, `not_writable`, `other_owner`, `unsupported_remote`, `unsafe_config`, `git_missing`, `credentials_missing`, `credentials_refused`, `ssh_key_refused`, `unknown_host_key`.
- **Failed:** `unreachable`, `remote_timeout`, `remote_not_found` (or the account may not read it), `fetch_failed`, `update_failed` (git could not fast-forward, and the repository was found unchanged), `pull_failed`.
- **Stopped, tried at the next interval:** `busy` (another git program held the repository's lock), `changed_meanwhile` (the branch moved while Clarion checked it), `stopped`.
- **`interrupted`**: see below.

**Back-off.** The remote and credential failures (`credentials_missing`, `credentials_refused`, `ssh_key_refused`, `unknown_host_key`, `unreachable`, `remote_timeout`, `remote_not_found`, `fetch_failed`) back off: the waits after consecutive failures are 1, 2, 4, 8 and 16 hours, then 24 hours (twice the previous wait each time, starting from the interval, at most 24 hours). The screen shows the next attempt. `busy` and `stopped` leave the count and the wait as they were; any other result resets the count, and a changed remote address starts it again. Pull now tries at once during a back-off, and its failure counts. Every result that does not back off is tried again one interval after its attempt started.

### Interrupted pulls are reported, never repaired

When a fast-forward did not finish (the worker was killed, the time limit hit, a disk or permission error), the result is `interrupted`: "The last pull was interrupted while it updated the branch or files. The repository may need your attention; Clarion will not pull it until it is consistent again." Clarion never resets, checks out or cleans anything to repair it.

When git's fast-forward fails, git's own text decides the result only when git wrote nothing: another program held `index.lock` (`busy`), or git refused before writing (`update_failed`). Every other ending is examined by a consistency check first: no lock file left (`index.lock`, `HEAD.lock`, `packed-refs.lock`, a branch's lock), `HEAD` names a commit, and none of the files the update changes differs from `HEAD` in the index or the work tree. A consistent repository is then reported by where `HEAD` is: at the fetched commit `pulled`, at the old one `update_failed` (or `not_writable` for a permission error), anywhere else `changed_meanwhile`. A repository that is not consistent, or cannot be checked, is `interrupted`. A worker that died during the update is found by the sweep once the pull's lease (120 seconds) lapses.

While a project is marked interrupted, each later attempt (at the interval, or Pull now) runs only the consistency check: no fetch. The mark stays until that check finds the repository consistent, whatever ends the attempt before it (a pause, the switch, a failure). Once it is consistent, the same attempt clears the mark and pulls normally. So after fixing the repository by hand (for example `git status`, then `git merge --abort` or removing a stale lock), press **Pull now**.

### One thing at a time

A pull never runs beside a check of the same project or a description or change-note request reading it, and two pulls of one project never run at once: each takes a lease on the project's row on this node, and the others wait for it. A check that is due while a pull runs is taken by the next sweep after it. A pull that finds the project busy gives its turn back, and the next sweep queues it again.

### Facts and change notes after a pull

A pull writes nothing shared. When it moved the branch or the tracking branch, it makes the project due for a check, so the next minute's check publishes the new last commit and commit counts at once, and the change-note rule writes a note for the pulled commits (at most one an hour, under the shared model limits). Ahead and behind counts changed only by a fetch are shared at most hourly while pulling is on for the node (see [Sharing changes](#how-checks-run)).

Pull state is per node, in unshared columns of `project_portfolio_locations`. It is removed with the project or its row on this node, cleared by a move, and cleared when the project changes between git repository and plain directory (the switch and the next due time are kept).

## API

All routes are under `/api/clarion-app/project-portfolio`, behind `auth:api`, and scoped to the signed-in user:

| Method | Path | What it does |
|---|---|---|
| `GET` | `projects` | Lists your projects. |
| `POST` | `projects` | Adds a project. |
| `GET` | `projects/{id}` | Shows one project. |
| `GET` | `projects/{id}/change-notes` | Lists one project's change notes, newest first, 20 a page. |
| `PATCH` | `projects/{id}` | Renames a project. |
| `POST` | `projects/{id}/check` | Checks a project now. |
| `POST` | `projects/{id}/pause` | Pauses a project's checks. |
| `POST` | `projects/{id}/resume` | Resumes a project's checks. |
| `POST` | `projects/{id}/move` | Moves a project to this node. |
| `PUT` | `projects/{id}/pulling` | Switches pulling on or off for a project on this node (`enabled`, a boolean). |
| `POST` | `projects/{id}/pull` | Pull now (`202`). Adds nothing while a pull of the project is queued or running. |
| `DELETE` | `projects/{id}` | Removes a project. |
| `GET` | `settings/analysis-model` | Shows this node's analysis model, the servers and models to choose from, and the limits. |
| `PUT` | `settings/analysis-model` | Chooses this node's analysis model (`server_id`, `model`). |
| `DELETE` | `settings/analysis-model` | Clears this node's analysis model. |
| `POST` | `settings/analysis-model/test` | Starts a Test of a server and model (`202`); `409 test_in_progress` while your previous Test is still running. |
| `GET` | `settings/analysis-model/test` | Shows your latest Test, or `null`. |
| `GET` | `settings/node` | Shows this node's settings: allowed locations (each with `key`, `path`, `status`, `whole_disk`), pulling, both intervals and both model request limits, each with its `source` (`settings` or `configuration`), and `changed_at`. |
| `PUT` | `settings/node/{setting}` | Saves `pull_enabled` (a boolean), `pull_interval_minutes`, `scan_interval_minutes`, `requests_per_run` or `requests_per_day` (`value`, a whole number or a string of digits). |
| `DELETE` | `settings/node/{setting}` | Resets one of those five, or `allowed_locations`, to the node's configuration. |
| `POST` | `settings/node/allowed-locations` | Adds an allowed location (`path`, and `confirm_whole_disk: true` for the root directory). |
| `GET` | `settings/node/allowed-locations/{key}/removal` | Counts this node's projects that only that location allows (`affected_projects`). |
| `DELETE` | `settings/node/allowed-locations/{key}` | Removes an allowed location. |

Each project carries `description` (`text`, `produced_at`, `model`, or `null`), `summary_pending` and `summary_pending_reason` (`code`, `message`, and `eligible_at` for `once_an_hour`, or `null`). The list's `meta.analysis_model` is `set`, `unset`, `server_gone` or `unavailable`.

Each project also carries `latest_change_note`: its newest note (`id`, `text`, `written_at`, `period_start`, `period_end`, `model`, `change_kind`), or `null`. The list reads the latest notes of all its projects in one query.

`GET projects/{id}/change-notes` answers `{ "data": [notes], "meta": { "next_cursor" } }`. Pass `next_cursor` back as `?before=` for the next page; it is `null` on the last page. A cursor that cannot be read answers `422 invalid_cursor` ("That page of change notes could not be found. Reload the project."). Another user's project, a removed project and an unknown id all answer `404`. It works on every node of the owner, whether or not that node holds the project, and it only reads.

On the node that holds a git project, each project also carries `pull`: `node_enabled`, `enabled`, `interval_minutes`, `state` (`off_node`, `off`, `paused`, `missing`, `interrupted`, `pulling`, `queued`, `never`, or the last result's group: `pulled`, `up_to_date`, `ahead`, `diverged`, `refused`, `failed`, `stopped`), `state_message`, `result` (`code`, `message`, `at`, `needs_setup`, or `null`), `commits`, `ahead`, `behind`, `fetched_at`, `next_attempt_at`, `backing_off` and `can_pull_now`. It is `null` on other nodes and for plain directories. It is read from the row the resource already loads and the node's settings, which a request reads once however many projects it lists. `next_attempt_at` is when the project is next due under the pull interval in effect (see [Switches and timing](#switches-and-timing)). `git.diverged` is true on every node when the shared figures are both above zero, and on the holding node also when its last pull found the branch diverged. The pull switch is refused with `409 pulling_off_node` or `not_git`; Pull now with `pulling_off_node`, `pulling_off`, `paused`, `missing` or `not_git`; both, like the other actions, with `not_on_this_node` or `needs_re_add` on a node that does not hold the project.

Refusals are `{ "reason", "message" }` with a fixed sentence. A project that is not yours, was removed, or does not exist answers `404` with `{ "message": "No project with this id is in your portfolio." }`, the same body with `APP_DEBUG` on or off, and is not written to the log. What the assistant may call is described next.

## What the assistant may do

The assistant (`clarion-app/llm-client`) is offered four operations, all of them reads or a refresh of what is already there:

| Operation | Id | What it returns |
|---|---|---|
| List projects | `projectPortfolio.projects.index` | Your projects with their stored facts: last change time, branch, uncommitted work, languages, activity state (active, quiet or dormant), description, latest change note, and whether each is paused, missing or waiting for its summary. |
| Show a project | `projectPortfolio.projects.show` | The same facts for one project, by id. |
| Change notes | `projectPortfolio.projects.changeNotes` | One project's change notes, newest first, 20 a page (`before` for older ones). |
| Scan now | `projectPortfolio.projects.check` | Checks a project you already added now instead of at its next scheduled check (`202`, the project). It adds, moves, pulls and pauses nothing; a paused project, or one on another node, answers the same `409` the screen gets. |

Each of the four has a plain-language summary in the generated API document, which is what the assistant searches and reads. Every other portfolio operation (add, rename, remove, pause, resume, the pull switch, Pull now, move, the five analysis-model settings operations and the six node settings operations) is still documented for people, with a description that ends `Not offered to the assistant.`, but has no summary, so the assistant is not offered it. A route added to the package later is hidden the same way until it is deliberately offered.

Not offered is also refused:

- **At the route.** Every portfolio route answers the assistant `403` with `{ "reason": "not_offered_to_assistant", "message": "The assistant cannot do this. The owner can do it on the Portfolio screens." }` unless it is one of the four, before the request is validated or anything is read or changed. This holds however the call got there: named by its id, approved by the owner at a confirmation prompt, or redirected from one of the four by a `?`, `#` or `../` in the id it was given. Your screens, and any other client, reach every route as before.
- **Before the call is sent.** The package adds ten patterns to `llm-client.api_denylist` for pause, resume, the pull switch and Pull now, move and the settings (the analysis model and the node settings), so the assistant's validator rejects those without sending anything. Add, rename and remove share their paths with list and show, so the denylist cannot name them; for them the route-side refusal above is the defence.

What to know:

- **How the assistant is recognised.** The route-side refusal recognises the assistant by the name of the access token `llm-client` creates for each of its calls, `McpToolCall`. If a future `llm-client` renames that token, or calls the API on the assistant's behalf some other way, the refusal stops recognising it and only the denylist and the confirmation prompt remain: add and rename would then run when named, removal after one approval, and every portfolio route would again be reachable through the four by `?`, `#` or `../` in an id. This package's real-database tests mint the token with `llm-client`'s own code, so they catch a rename when this package's dependencies are updated; updating `llm-client` alone on a node is not covered. (Follow-up for `llm-client`: export the name, or mark assistant requests explicitly.) When the token's name cannot be read at all, the call is treated as the assistant's and refused on everything but the four.
- **A refused removal can still show a confirmation prompt.** The assistant asks you before it sends any `DELETE`. Approving it gets the refusal sentence; nothing is removed.
- **What the reads hand to the assistant.** They return what the screens show: commit subjects, manifest names, model-written descriptions and change notes built from repository content, the analysis model's name and state, each project's absolute path and node name, and scan error text. Repository content can therefore try to steer the assistant; with the refusal in place the most it can cause in the portfolio is a scan.
- **The four can carry a call into other packages.** The assistant fills an id into the path without encoding it, and its HTTP client removes `../` before sending, so show, change notes and scan now with an id like `../../<other-package>/…?` reach another package's routes with the assistant's token, past that package's denylist entries. The portfolio cannot refuse a request that leaves its own routes; each package must refuse the assistant on its own routes. (This already exists through every offered operation with a path parameter, in any package.)
- **Run the node with `APP_DEBUG=false`** while the assistant is used. The portfolio's own failures are fixed sentences either way, but an unexpected server error (`500`) rendered with debug on carries file paths and a trace.

**After installing or updating this package** on a node: run `php artisan queue:restart` (and `php artisan config:cache` again if the node caches its config: a cache built before the update keeps the old patterns, which refuse the four), then `php artisan llm-client:reindex` so the assistant's search finds the four. The reindex needs `clarion-app/llm-client` at `2f95b6a` or later: older versions write `llm-client`'s own over-long summaries uncut, which strict MariaDB refuses (`1406 Data too long for column 'summary'`), so the reindex stops before any portfolio operation is indexed. Update `llm-client` on the node first (`composer update clarion-app/llm-client`, or install this package with `-W` so its dependencies update with it).

## Development

The package declares `laravel/framework ^11.50|^13.0`: live hosts still run Laravel 11, and the package must keep loading there. Its own test harness runs Laravel 13 (`orchestra/testbench` ^11.5, PHPUnit 11.5). Use nothing that exists only in Laravel 12 or 13 (for example `HasVersion4Uuids`, `Builder::fillAndInsert()`, `FormRequest::model()`, or `Context::remember`/`increment`/`scope`/`except`). The two models with UUID ids (`DescriptionRequest`, `ModelTest`) use `Models\Concerns\HasOrderedUuids`, which keeps Laravel 11's time-prefixed version-4 ids (`Str::orderedUuid()`) on both lines; a new model with a UUID id uses it too, not `HasUuids`. A host that installs this package through a path repository with a symlink (as the development host does) runs whatever is checked out here, so every state of `src/` must load and work on Laravel 11 as well.

```sh
composer install --no-interaction --no-progress
COMPOSER_PROCESS_TIMEOUT=0 composer test                                               # fast suite, SQLite :memory:, about 10 minutes
PROJECT_PORTFOLIO_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-db    # throwaway mariadb:11.8 container (Docker), about 20 minutes
```

The fast suite takes longer than Composer's 300 s script timeout (hence `COMPOSER_PROCESS_TIMEOUT=0`), and both take longer than a 10-minute shell call: run each in the background with its output in a log. Never run two of this package's suites (or two test runs) at once: the git tests share the system temporary directory, and one run's temporary files fail the other's no-leftover checks. The root `.specify/memory/checks.md` lists both commands; it is the reference for when each must run.

The real-database harness creates its own container, runs the package's and llm-client's migrations in it (and, for the assistant execution tests, `clarion-app/backend`'s Passport migrations, the schema an installed node has) and destroys it afterwards. Some tests use real git repositories and real filesystem permissions; the mode-000 tests are skipped when the suite runs as root. The pull tests use real git, ssh and http: the fast suite starts `/usr/sbin/sshd` unprivileged on 127.0.0.1 (the ssh tests skip with a message naming it when it is absent), `php -S` stand-in remotes, a local TCP listener and a pseudo-terminal through `script`, and needs git 2.40 or newer, `timeout`, util-linux `setsid` (with `--wait`), `script` and `ssh`. The model tests send real requests through llm-client to stand-in servers started with `php -S` on local ports; no real model is called.

### Temporary http-queue override

The package does not use `clarion-app/http-queue`, but it reaches it through `clarion-app/llm-client` (directly and through `clarion-app/backend`), and http-queue still declares `illuminate/support` and `illuminate/queue` `^11.0|^12.0`, which makes Laravel 13 unresolvable. Until http-queue allows Laravel 13 itself, `composer.json` carries a root-only `package` repository entry that redeclares `clarion-app/http-queue` `dev-main` at commit `5941d07ec5415b5348c7184a2b221dc8e0d9704f`, with the same autoload, service provider and `guzzlehttp/guzzle` constraint as the published package, and only the two illuminate constraints widened to `^11.0|^13.0` (the same entry llm-client and plaid-integration-backend carry). Composer reads `repositories` only from the root package, so hosts, other packages and Packagist never see it and keep resolving the real http-queue. It is removed by the change that widens http-queue's own constraint (task 4 of the Laravel 13 upgrade roadmap), together with the same entry in llm-client and plaid-integration-backend; do not remove it on its own. Until then the harness tests the pinned commit, not http-queue's latest `main`.

### Upgrade fixtures

`tests/Fixtures/upgrade/*.json` hold what Laravel 11 published, answered, stored and generated (replicated payloads, API responses, the assistant's operation list, saved state, ids). The pins under `tests/*/Upgrade/`, `LedgerPruneTieRealDbTest` and `ReplicatedPayloadApplyStrictTest` compare what the package does now against them. They were captured on the Laravel 11 harness by `tests/Fixtures/upgrade/GenerateUpgradeFixtures.php`, which no suite collects: it is run by path, one method at a time (`./vendor/bin/phpunit tests/Fixtures/upgrade/GenerateUpgradeFixtures.php --filter <method>`), and refuses to run on any line but 11. Never regenerate them on 13, and never to make a test pass; on 11, only when a model gains a column. A whole-class run would rewrite the random-valued fixtures (ids) as well.
