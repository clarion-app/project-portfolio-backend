<?php

namespace ClarionApp\ProjectPortfolio\Http\Resources;

use ClarionApp\ProjectPortfolio\Describe\DescriptionContext;
use ClarionApp\ProjectPortfolio\Describe\SummaryState;
use ClarionApp\ProjectPortfolio\Models\Project;
use ClarionApp\ProjectPortfolio\Models\ProjectLocation;
use ClarionApp\ProjectPortfolio\Notes\ChangeNotes;
use ClarionApp\ProjectPortfolio\Portfolio\ActivityState;
use ClarionApp\ProjectPortfolio\Portfolio\AtRisk;
use ClarionApp\ProjectPortfolio\Portfolio\Holding;
use ClarionApp\ProjectPortfolio\Portfolio\HoldingVerdict;
use ClarionApp\ProjectPortfolio\Pull\PullState;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use ClarionApp\ProjectPortfolio\Support\NodeNames;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Project object. Building it writes nothing: Holding::verdict() is
 * pure (the row's epoch is raised only by the sweep), so every GET is read-only. `location_key` and `holder_epoch` are
 * never in the resource.
 */
class ProjectResource extends JsonResource
{
    /** @return array<string, mixed> exactly the API's keys, in order */
    public function toArray(Request $request): array
    {
        $project = $this->resource;
        $settings = NodeSettings::forRequest($request);
        $thisNode = NodeIdentity::current();
        $row = $thisNode !== null
            ? ProjectLocation::where('node_id', $thisNode)->where('project_id', $project->id)->first()
            : null;

        [$heldHere, $nodeId, $needsReAdd] = self::holding($project, $row, $thisNode);
        $heldRow = ($heldHere && $row !== null) ? $row : null;
        $latestNote = ChangeNotes::latestOf($request, $project);
        $summary = SummaryState::of(
            $project,
            ($heldHere && $row !== null) ? $row : null,
            DescriptionContext::for($request),
            $latestNote,
        );

        return [
            'id'               => $project->id,
            'name'             => $project->name,
            'directory_name'   => $project->directory_name,
            'kind'             => $project->kind,
            'languages'        => $project->languages ?? [],
            'manifest'         => self::manifest($project),
            'activity_state'   => ActivityState::of($project->last_change_at, now()),
            'at_risk'          => AtRisk::of($project, now()),
            'paused'           => (bool) $project->paused,
            'missing'          => (bool) $project->missing,
            'first_seen_at'    => self::time($project->first_seen_at),
            'last_change_at'   => self::time($project->last_change_at),
            'git'              => $project->kind === 'git' ? self::git($project, $heldRow) : null,
            'plain'            => $project->kind === 'plain' ? ['newest_mtime' => self::time($project->plain_newest_mtime)] : null,
            'file_count'       => $project->file_count,
            'file_count_capped' => (bool) $project->file_count_capped,
            'node_id'          => $nodeId,
            'node_name'        => NodeNames::nameOf((string) $nodeId),
            'held_here'        => $heldHere,
            'needs_re_add'     => $needsReAdd,
            'location'         => ($heldHere && $row !== null) ? self::location($row, $settings->scanIntervalMinutes) : null,
            'description'      => self::description($project),
            'latest_change_note' => $latestNote === null ? null : ChangeNoteResource::shape($latestNote),
            'summary_pending'  => $summary['pending'],
            'summary_pending_reason' => $summary['reason'],
            'pull'             => PullState::of($project, $heldRow, now(), $settings),
        ];
    }

    /**
     * held_here, node_id and needs_re_add. With a location row on this
     * node, held_here is true when the verdict is Holds or HoldsStale and
     * node_id is then this node (the effective holder, even while a stale
     * replicated row still names the old one); otherwise node_id is the
     * record's. Without a location row, held_here is the record naming this
     * node (and then needs_re_add).
     *
     * @return array{0: bool, 1: string, 2: bool}
     */
    private static function holding(Project $project, ?ProjectLocation $row, ?string $thisNode): array
    {
        if ($row !== null && $thisNode !== null) {
            $verdict = Holding::verdict($project, $row, $thisNode);
            if ($verdict === HoldingVerdict::Holds || $verdict === HoldingVerdict::HoldsStale) {
                return [true, $thisNode, false];
            }

            return [false, (string) $project->node_id, false];
        }

        $heldHere = $thisNode !== null && $project->node_id === $thisNode;

        return [$heldHere, (string) $project->node_id, $heldHere];
    }

    /**
     * The shared description: plain text, when it was produced and the
     * model that wrote it; null when the record has none.
     *
     * @return array{text: string, produced_at: string|null, model: string|null}|null
     */
    private static function description(Project $project): ?array
    {
        if ($project->description === null) {
            return null;
        }

        return [
            'text'        => (string) $project->description,
            'produced_at' => self::time($project->description_at),
            'model'       => $project->description_model,
        ];
    }

    /** @return array<string, mixed>|null */
    private static function manifest(Project $project): ?array
    {
        if ($project->manifest_kind === null) {
            return null;
        }

        return [
            'kind'        => $project->manifest_kind,
            'name'        => $project->manifest_name,
            'description' => $project->manifest_description,
        ];
    }

    /**
     * The shared git facts. `diverged` is ahead and behind both above 0 in
     * the shared figures; on the holding node it is also true when the
     * last pull found the branch diverged (the shared figures may not have
     * caught up yet). Other nodes go by the shared figures only.
     *
     * @return array<string, mixed>
     */
    private static function git(Project $project, ?ProjectLocation $heldRow): array
    {
        $diverged = (int) $project->git_ahead > 0 && (int) $project->git_behind > 0;
        if (! $diverged && $heldRow !== null && $heldRow->pull_result === 'diverged') {
            $diverged = true;
        }

        return [
            'branch'              => $project->git_branch,
            'detached'            => (bool) $project->git_detached,
            'has_upstream'        => (bool) $project->git_has_upstream,
            'ahead'               => $project->git_ahead,
            'behind'              => $project->git_behind,
            'uncommitted'         => $project->git_uncommitted,
            'uncommitted_since'   => self::time($project->git_uncommitted_since),
            'last_commit_at'      => self::time($project->git_last_commit_at),
            'last_commit_subject' => $project->git_last_commit_subject,
            'commits_7d'          => $project->git_commits_7d,
            'commits_30d'         => $project->git_commits_30d,
            'diverged'            => $diverged,
        ];
    }

    /** @return array<string, mixed> */
    private static function location(ProjectLocation $row, int $scanInterval): array
    {
        $checking = $row->claim_token !== null
            && $row->claimed_until !== null
            && $row->claimed_until->isFuture();

        return [
            'path'               => $row->path,
            'last_checked_at'    => self::time($row->last_checked_at),
            'next_check_at'      => self::time(self::nextCheck($row, $scanInterval)),
            'check_requested_at' => self::time($row->check_requested_at),
            'checking'           => $checking,
            'error'              => $row->error_code !== null
                ? ['code' => $row->error_code, 'message' => $row->error_message]
                : null,
        ];
    }

    /**
     * When the location is next due, as the scan sweep decides it: the
     * stored time, or the last check plus the interval in effect when that
     * is earlier (a shortened interval). Never checked: the stored time.
     */
    private static function nextCheck(ProjectLocation $row, int $scanInterval): mixed
    {
        if ($row->last_checked_at === null || $row->next_check_at === null) {
            return $row->next_check_at;
        }

        $byInterval = $row->last_checked_at->copy()->addMinutes($scanInterval);

        return $byInterval->lessThan($row->next_check_at) ? $byInterval : $row->next_check_at;
    }

    private static function time(mixed $value): ?string
    {
        return $value !== null ? $value->toIso8601String() : null;
    }
}
