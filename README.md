# project-portfolio-backend

The backend of `@clarion-app/project-portfolio`. You add directories on a Clarion node as projects. The node checks each one on a schedule and stores a short set of facts about it, which the Portfolio and Project screens in `project-portfolio-frontend` show:

- whether it is a git repository or a plain directory;
- for a git repository: its branch, its last commit and the commit counts for the last 7 and 30 days;
- whether it has uncommitted changes;
- its languages and manifests (`composer.json`, `package.json` and so on);
- when it last changed.

Nothing on disk is ever written: the node only reads.

## Configuration

| Variable | Default | Meaning |
|---|---|---|
| `PROJECT_PORTFOLIO_ALLOWED_ROOTS` | empty | A `:`-separated list of directories that projects may live under. Each entry is resolved with `realpath`. While the list is empty, nothing can be added on this node. |
| `PROJECT_PORTFOLIO_SCAN_INTERVAL_MINUTES` | `15` | How often each project is checked. |
| `PROJECT_PORTFOLIO_GIT_BINARY` | `git` | The git program used by the checks. |

**Requirements:**

- git 2.45 or newer. It refuses lazy fetches in partial clones; older versions still block every network transport.
- The operating system account that runs the scheduler and the queue worker needs **read** access to every project. No write access is wanted.
- The add request checks readability under the web server's account. That check is only advisory: when the background account cannot read the directory, the first check shows the project's `unreadable` error.
- Do not put allowed roots on network mounts that can hang. A check that hangs is stopped at its time limit, but it holds up that minute's run.

**Deployment:** run the migration on every node before adding projects on any of them. The project record is shared between nodes through the MultiChain bridge.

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

## API

All routes are under `/api/clarion-app/project-portfolio`, behind `auth:api`, and scoped to the signed-in user:

| Method | Path | What it does |
|---|---|---|
| `GET` | `projects` | Lists your projects. |
| `POST` | `projects` | Adds a project. |
| `GET` | `projects/{id}` | Shows one project. |
| `PATCH` | `projects/{id}` | Renames a project. |
| `POST` | `projects/{id}/check` | Checks a project now. |
| `POST` | `projects/{id}/pause` | Pauses a project's checks. |
| `POST` | `projects/{id}/resume` | Resumes a project's checks. |
| `POST` | `projects/{id}/move` | Moves a project to this node. |
| `DELETE` | `projects/{id}` | Removes a project. |

Refusals are `{ "reason", "message" }` with a fixed sentence. The operations are hidden from the assistant: they have no summary in the generated API document, and both package paths are added to `llm-client.api_denylist`.

## Development

```sh
composer install
composer test                                                # SQLite in memory
PROJECT_PORTFOLIO_REAL_DB_STRICT=1 composer test:real-db    # throwaway mariadb:11.8 container (Docker)
```

The real-database harness creates its own container, runs the package migration in it and destroys it afterwards. Some tests use real git repositories and real filesystem permissions; the mode-000 tests are skipped when the suite runs as root.
