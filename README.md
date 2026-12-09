# project-portfolio-backend

The backend of `@clarion-app/project-portfolio`. You add directories on a Clarion node as projects. The node checks each one on a schedule and stores a short set of facts about it, which the Portfolio and Project screens in `project-portfolio-frontend` show:

- whether it is a git repository or a plain directory;
- for a git repository: its branch, its last commit and the commit counts for the last 7 and 30 days;
- whether it has uncommitted changes;
- its languages and manifests (`composer.json`, `package.json` and so on);
- when it last changed.

Nothing on disk is ever written: the node only reads.

Each project can also get a short description, about 80 words, written by a language model that you choose for the node. See [Project descriptions](#project-descriptions). The same model writes dated change notes: one to three sentences saying what changed in a project since its last note, at most one an hour. See [Change notes](#change-notes).

## Configuration

| Variable | Default | Meaning |
|---|---|---|
| `PROJECT_PORTFOLIO_ALLOWED_ROOTS` | empty | A `:`-separated list of directories that projects may live under. Each entry is resolved with `realpath`. While the list is empty, nothing can be added on this node. |
| `PROJECT_PORTFOLIO_SCAN_INTERVAL_MINUTES` | `15` | How often each project is checked. |
| `PROJECT_PORTFOLIO_GIT_BINARY` | `git` | The git program used by the checks. |
| `PROJECT_PORTFOLIO_DESCRIBE_PER_RUN` | `20` | The most model requests one run may send, descriptions and change notes together. A run starts at most once a minute. |
| `PROJECT_PORTFOLIO_DESCRIBE_PER_DAY` | `200` | The most model requests the node may send in any rolling 24 hours, descriptions and change notes together. |

The two limits kept their names when change notes were added, so existing configuration still applies; they now count both kinds of request. Both must be whole numbers of at least 0; anything else stops the application from booting with a message naming the key. `0` in either turns descriptions and change notes off on the node. Run `php artisan config:clear` (or `config:cache`) after changing them.

**Requirements:**

- `clarion-app/llm-client` (the assistant), a Composer dependency, with its own migrations run on the node: descriptions and change notes are sent through it. When the assistant is not available on a node, its facts are still checked, but descriptions, change notes and the analysis model setting are unavailable there.
- git 2.45 or newer. It refuses lazy fetches in partial clones; older versions still block every network transport.
- The operating system account that runs the scheduler and the queue worker needs **read** access to every project. No write access is wanted.
- The add request checks readability under the web server's account. That check is only advisory: when the background account cannot read the directory, the first check shows the project's `unreadable` error.
- Do not put allowed roots on network mounts that can hang. A check that hangs is stopped at its time limit, but it holds up that minute's run.

**Deployment:** run the migration on every node before adding projects on any of them. The project record is shared between nodes through the MultiChain bridge.

**Upgrading to descriptions:** run the package migration on **every** node of the network before deploying the new code to **any** of them. The upgrade adds four columns to the shared project record (`description`, `description_at`, `description_model`, `description_fingerprint`), and every save after the upgrade publishes them. A node that has not run the migration cannot apply those items: it stops on the unknown column until it is migrated.

**Upgrading to change notes:** again, run the package migration on **every** node before deploying the new code to **any** of them. The migration (`2026_12_10_000001_add_change_notes`) adds one shared table, `project_portfolio_change_notes`, whose rows are published to the other nodes; a node without that table cannot apply them. It also adds per-node state (see [Per-node tables](#per-node-tables)). It is additive: running it twice changes nothing, and no existing column changes.

Upgrading causes no burst of requests. Each existing project gets its starting point from its next check, silently: no note is written for its past history, and nothing is sent until the project changes after that check.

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

`project-portfolio:describe` is scheduled every minute. It only decides and queues; it reads no project and calls no model. When the node has a ready model and something to describe, it starts a run. The run is a chain of `DescribeProjectJob`s, one model request each, one after another, at most `PROJECT_PORTFOLIO_DESCRIBE_PER_RUN` of them. A new run starts only after the previous one has ended.

A project held by this node is described when:

- it has been checked successfully at least once, is not paused and is not missing;
- its README or manifests differ from the ones its current description was written from (or it has no description yet);
- its last description is at least 24 hours old (a project gets at most one new description a day);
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

Descriptions and change notes share these limits, the back-off and the one-request-at-a-time rule (see [Change notes](#change-notes)). Every attempt that may have reached the server counts towards `PROJECT_PORTFOLIO_DESCRIBE_PER_DAY`, including one that failed because the server could not be reached, timed out or answered with an error. Requests refused before sending (a spending limit or an invalid request) do not count.

- **Server failure** (unreachable, timed out, an error answer): the run ends and the node pauses all model requests, descriptions and change notes, for one scan interval (`PROJECT_PORTFOLIO_SCAN_INTERVAL_MINUTES`). A server that is down therefore uses at most one request of the daily limit per scan interval. The project shows the assistant's failure sentence and is tried again after its next check.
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
| `limits_zero` | Descriptions are turned off on this node by its configuration. |
| `in_progress` | A description is being written now. |
| `last_failed` | The sentence of the last failure. |
| `server_backoff` | The chosen model server failed recently. Descriptions resume after a short pause. |
| `once_a_day` | A project gets at most one new description a day. (With `eligible_at`.) |
| `daily_limit` | This node has made its daily number of model requests. Descriptions continue as the count drops. |
| `waiting` | Waiting for its turn. Model requests are made one at a time, a limited number each minute. |

The `daily_limit` and `waiting` sentences said "description requests" and "Descriptions are written one at a time" before change notes were added; they now say "model requests", because the count and the queue cover both kinds.

Summary pending also covers an owed change note; see [Summary pending for change notes](#summary-pending-for-change-notes).

On other nodes a project without a description shows Summary pending with no reason. Nothing stores "pending": it is worked out each time a project is read.

### Per-node tables

`project_portfolio_settings`, `project_portfolio_describe_lanes`, `project_portfolio_description_requests`, `project_portfolio_model_tests` and `project_portfolio_note_listings` stay on the node; no MultiChain stream is created for them. So do the change-note columns of `project_portfolio_locations` (the starting point, what the last check saw, the hour anchor after a move and the attempt bookkeeping). The request count keeps 48 hours of rows, of both kinds, and prunes older ones. The only shared table change notes add is `project_portfolio_change_notes`.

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
- A change is noted at the earliest one scan interval (`PROJECT_PORTFOLIO_SCAN_INTERVAL_MINUTES`) plus about a minute after it was made, later when the hour since the previous note has not passed.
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
| `limits_zero` | Model work is turned off on this node by its configuration. |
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
| `DELETE` | `projects/{id}` | Removes a project. |
| `GET` | `settings/analysis-model` | Shows this node's analysis model, the servers and models to choose from, and the limits. |
| `PUT` | `settings/analysis-model` | Chooses this node's analysis model (`server_id`, `model`). |
| `DELETE` | `settings/analysis-model` | Clears this node's analysis model. |
| `POST` | `settings/analysis-model/test` | Starts a Test of a server and model (`202`); `409 test_in_progress` while your previous Test is still running. |
| `GET` | `settings/analysis-model/test` | Shows your latest Test, or `null`. |

Each project carries `description` (`text`, `produced_at`, `model`, or `null`), `summary_pending` and `summary_pending_reason` (`code`, `message`, and `eligible_at` for `once_a_day`, or `null`). The list's `meta.analysis_model` is `set`, `unset`, `server_gone` or `unavailable`.

Each project also carries `latest_change_note`: its newest note (`id`, `text`, `written_at`, `period_start`, `period_end`, `model`, `change_kind`), or `null`. The list reads the latest notes of all its projects in one query.

`GET projects/{id}/change-notes` answers `{ "data": [notes], "meta": { "next_cursor" } }`. Pass `next_cursor` back as `?before=` for the next page; it is `null` on the last page. A cursor that cannot be read answers `422 invalid_cursor` ("That page of change notes could not be found. Reload the project."). Another user's project, a removed project and an unknown id all answer `404`. It works on every node of the owner, whether or not that node holds the project, and it only reads.

Refusals are `{ "reason", "message" }` with a fixed sentence. The operations, the settings, Test and the change-notes listing included, are hidden from the assistant: they have no summary in the generated API document, and both package paths are added to `llm-client.api_denylist`.

## Development

```sh
composer install
composer test                                                # SQLite in memory
PROJECT_PORTFOLIO_REAL_DB_STRICT=1 composer test:real-db    # throwaway mariadb:11.8 container (Docker)
```

The real-database harness creates its own container, runs the package's and llm-client's migrations in it and destroys it afterwards. Some tests use real git repositories and real filesystem permissions; the mode-000 tests are skipped when the suite runs as root. The model tests send real requests through llm-client to stand-in servers started with `php -S` on local ports; no real model is called.
