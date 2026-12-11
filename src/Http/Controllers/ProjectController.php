<?php

namespace ClarionApp\ProjectPortfolio\Http\Controllers;

use ClarionApp\ProjectPortfolio\Describe\DescriptionContext;
use ClarionApp\ProjectPortfolio\Http\ProjectNotFound;
use ClarionApp\ProjectPortfolio\Http\Requests\AddProjectRequest;
use ClarionApp\ProjectPortfolio\Http\Requests\MoveProjectRequest;
use ClarionApp\ProjectPortfolio\Http\Requests\RenameProjectRequest;
use ClarionApp\ProjectPortfolio\Http\Requests\SetPullingRequest;
use ClarionApp\ProjectPortfolio\Http\Resources\ChangeNoteResource;
use ClarionApp\ProjectPortfolio\Http\Resources\ProjectResource;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Notes\ChangeNotes;
use ClarionApp\ProjectPortfolio\Portfolio\ActionRefusal;
use ClarionApp\ProjectPortfolio\Portfolio\AllowedRoots;
use ClarionApp\ProjectPortfolio\Portfolio\AlreadyAddedRefusal;
use ClarionApp\ProjectPortfolio\Portfolio\PathChecks;
use ClarionApp\ProjectPortfolio\Portfolio\PathRefusal;
use ClarionApp\ProjectPortfolio\Portfolio\ProjectActions;
use ClarionApp\ProjectPortfolio\Portfolio\ProjectAdder;
use ClarionApp\ProjectPortfolio\Portfolio\ProjectMover;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The project endpoints: list, add, show, rename, check now, pause, resume,
 * the pull switch, Pull now, remove, move and the change notes. Every lookup is owner-scoped (another
 * user's project, a trashed one and an unknown id answer 404 identically).
 */
class ProjectController
{
    /**
     * List the owner's projects with the facts stored for each: last change time, branch, uncommitted work, languages, activity state (active, quiet or dormant), short description and latest change note, and whether it is paused, missing or waiting for its summary.
     *
     * GET /projects — all of the user's live projects, ordered by
     * last_change_at desc, with meta (node_id, adding_enabled,
     * analysis_model).
     */
    public function index(Request $request): JsonResponse
    {
        $projects = Project::where('user_id', $request->user()->id)
            ->orderByDesc('last_change_at')
            ->get();

        $nodeId = NodeIdentity::current();
        ChangeNotes::preload($request, (string) $request->user()->id, $projects);

        return response()->json([
            'data' => ProjectResource::collection($projects),
            'meta' => [
                'node_id'        => $nodeId,
                'adding_enabled' => $nodeId !== null && self::anyAllowedDirectory($request),
                'analysis_model' => DescriptionContext::for($request)->analysisModelMeta(),
            ],
        ]);
    }

    /**
     * Add a directory on this node to the owner's portfolio and queue its first check.
     *
     * POST /projects — resolve the path, refuse with the fixed sentence, or
     * create the record and the location (due now) and queue a check.
     */
    public function store(AddProjectRequest $request): JsonResponse
    {
        $nodeId = NodeIdentity::current();
        [$refusal, $realPath] = PathChecks::check($nodeId, (string) $request->input('path'));

        if ($refusal !== null) {
            return self::refusal($refusal);
        }

        try {
            $project = ProjectAdder::add($nodeId, $request->user()->id, $realPath);
        } catch (AlreadyAddedRefusal) {
            return self::refusal(PathRefusal::AlreadyAdded);
        }

        return response()->json(new ProjectResource($project), 201);
    }

    /**
     * Show one of the owner's projects by id with the facts stored for it: last change time, branch, uncommitted work, languages, activity state (active, quiet or dormant), short description and latest change note, and whether it is paused, missing or waiting for its summary.
     *
     * GET /projects/{id} — the resource.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(new ProjectResource($this->find($request, $id)));
    }

    /**
     * Rename one of the owner's projects.
     *
     * PATCH /projects/{id} — rename (a bridged field; works whether or not
     * this node holds the project).
     */
    public function update(RenameProjectRequest $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        ProjectActions::rename($project, (string) $request->input('name'));

        return response()->json(new ProjectResource($project));
    }

    /**
     * Scan one project the owner already added, by id, now instead of waiting for its schedule, so its stored facts are refreshed; it only checks the existing project and does not add, move, pull, pause or otherwise change it.
     *
     * POST /projects/{id}/check — check now (202, the check queued).
     * Refused 409 not_on_this_node / needs_re_add / paused.
     */
    public function check(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        try {
            ProjectActions::checkNow($project);
        } catch (ActionRefusal $e) {
            return self::conflict($e->reason);
        }

        return response()->json(new ProjectResource($project), 202);
    }

    /**
     * Pause the scheduled checks of one of the owner's projects on this node.
     *
     * POST /projects/{id}/pause — pause (200, idempotent). Refused 409
     * not_on_this_node / needs_re_add.
     */
    public function pause(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        try {
            ProjectActions::pause($project);
        } catch (ActionRefusal $e) {
            return self::conflict($e->reason);
        }

        return response()->json(new ProjectResource($project));
    }

    /**
     * Resume the scheduled checks of a paused project on this node and queue a check.
     *
     * POST /projects/{id}/resume — resume (202, the check queued;
     * idempotent). Refused 409 not_on_this_node / needs_re_add.
     */
    public function resume(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        try {
            ProjectActions::resume($project);
        } catch (ActionRefusal $e) {
            return self::conflict($e->reason);
        }

        return response()->json(new ProjectResource($project), 202);
    }

    /**
     * Switch pulling of git updates on or off for one project on this node.
     *
     * PUT /projects/{id}/pulling — the per-project pull switch on this node
     * (200, idempotent). Refused 409 not_on_this_node / needs_re_add,
     * pulling_off_node and not_git.
     */
    public function pulling(SetPullingRequest $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        try {
            ProjectActions::setPulling($project, $request->boolean('enabled'));
        } catch (ActionRefusal $e) {
            return self::conflict($e->reason);
        }

        return response()->json(new ProjectResource($project));
    }

    /**
     * Pull git updates for one project now, when its branch can fast-forward.
     *
     * POST /projects/{id}/pull — Pull now (202, queued, or the pull already
     * queued or running). Refused 409 not_on_this_node / needs_re_add,
     * pulling_off_node, pulling_off, paused, missing and not_git.
     */
    public function pull(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        try {
            ProjectActions::pullNow($project);
        } catch (ActionRefusal $e) {
            return self::conflict($e->reason);
        }

        return response()->json(new ProjectResource($project), 202);
    }

    /**
     * Remove one of the owner's projects from the portfolio.
     *
     * DELETE /projects/{id} — remove (204): this node's location row
     * deleted and the record soft-deleted, in one transaction. Allowed on
     * any node.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        ProjectActions::remove($project);

        return response()->json(null, 204);
    }

    /**
     * Move one of the owner's projects to this node, or point it at another directory on this node.
     *
     * POST /projects/{id}/move — move the project to this node, or point it
     * at another directory on this node. The add order: the
     * request rule (invalid), the node id, the owner-scoped lookup (404),
     * the add path checks, then the move's own refusals (already_held_here,
     * already_added). 202 with the resource, the check queued.
     */
    public function move(MoveProjectRequest $request, string $id): JsonResponse
    {
        $nodeId = NodeIdentity::current();
        if ($nodeId === null) {
            return self::refusal(PathRefusal::NodeNotConfigured);
        }

        $this->find($request, $id);

        [$refusal, $realPath] = PathChecks::check($nodeId, (string) $request->input('path'));
        if ($refusal !== null) {
            return self::refusal($refusal);
        }

        try {
            $project = ProjectMover::move($nodeId, $request->user()->id, $id, $realPath);
        } catch (ActionRefusal $e) {
            return self::conflict($e->reason);
        } catch (AlreadyAddedRefusal) {
            return self::refusal(PathRefusal::AlreadyAdded);
        }

        return response()->json(new ProjectResource($project), 202);
    }

    /**
     * List one project's change notes by id, newest first: dated plain-language notes describing the changes made to the project over each period; pass before to read older notes.
     *
     * GET /projects/{id}/change-notes — the project's change notes, newest
     * first, 20 per page; `before` is the cursor of the next page. A cursor
     * this endpoint did not give is refused (422). Read-only.
     */
    public function changeNotes(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id);
        $cursor = $request->query('before');

        $page = $cursor === null || is_string($cursor) ? ChangeNotes::page($project, $cursor) : null;
        if ($page === null) {
            return response()->json([
                'reason'  => ChangeNotes::INVALID_CURSOR,
                'message' => ChangeNotes::INVALID_CURSOR_MESSAGE,
            ], 422);
        }

        return response()->json([
            'data' => array_map(ChangeNoteResource::shape(...), $page['notes']),
            'meta' => ['next_cursor' => $page['next_cursor']],
        ]);
    }

    /**
     * Owner-scoped lookup: another user's, a trashed one and an unknown id
     * all answer the same fixed 404 (`ProjectNotFound`).
     *
     * @throws ProjectNotFound
     */
    private function find(Request $request, string $id): Project
    {
        return Project::where('user_id', $request->user()->id)->find($id)
            ?? throw new ProjectNotFound();
    }

    private static function refusal(PathRefusal $refusal): JsonResponse
    {
        return response()->json([
            'reason'  => $refusal->value,
            'message' => $refusal->message(),
        ], 422);
    }

    /** The API's 409 body: the reason and the fixed sentence. */
    private static function conflict(string $reason): JsonResponse
    {
        return response()->json([
            'reason'  => $reason,
            'message' => ActionRefusal::sentence($reason),
        ], 409);
    }

    /** Whether at least one allowed location in effect for this request resolves to a directory. */
    private static function anyAllowedDirectory(Request $request): bool
    {
        foreach (AllowedRoots::resolved(NodeSettings::forRequest($request)) as $root) {
            if (is_dir($root)) {
                return true;
            }
        }

        return false;
    }
}
