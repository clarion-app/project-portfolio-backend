<?php

namespace ClarionApp\ProjectPortfolio\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\ProjectPortfolio\Support\TextCut;
use Illuminate\Database\Eloquent\Model;

/**
 * DM: the bridged project record (UUID key, timestamps, soft deletes).
 * Readable on the owner's other nodes. Contains no path.
 *
 * Every string column written from disk or from a user is cut (TextCut,
 * multibyte-safe, control characters removed) before saving, in the mode
 * the design names for that column: line() for display text, cut() for
 * values that must stay byte-for-byte what is on disk.
 */
class Project extends Model
{
    use EloquentMultiChainBridge;

    /** The stream this model publishes to (the bridge reads it). */
    public $stream = 'project_portfolio_projects';

    protected $table = 'project_portfolio_projects';

    protected $guarded = [];

    /** @var array<string, array{0: 'line'|'cut', 1: int}> */
    private const TEXT_CUTS = [
        'name'                   => ['line', 120],
        'directory_name'         => ['cut', 255],
        'git_branch'             => ['cut', 255],
        'git_last_commit_subject' => ['line', 255],
        'manifest_name'          => ['line', 120],
        'manifest_description'   => ['line', 500],
        'description'            => ['line', 1000],
        'description_model'      => ['line', 255],
    ];

    protected function casts(): array
    {
        return [
            'git_detached'         => 'boolean',
            'git_has_upstream'     => 'boolean',
            'file_count_capped'    => 'boolean',
            'paused'               => 'boolean',
            'missing'              => 'boolean',
            'first_seen_at'        => 'datetime',
            'last_change_at'       => 'datetime',
            'git_uncommitted_since' => 'datetime',
            'git_last_commit_at'   => 'datetime',
            'plain_newest_mtime'   => 'datetime',
            'description_at'       => 'datetime',
            'languages'            => 'array',
        ];
    }

    /**
     * The row as the bridge publishes it. `languages` is given in the form
     * the table stores it (its JSON text), because a peer applies the item
     * with a raw statement that binds each value as it is and cannot bind
     * a list.
     *
     * @return array<string, mixed>
     */
    public function toArray()
    {
        $data = parent::toArray();

        if (isset($data['languages']) && is_array($data['languages'])) {
            $data['languages'] = json_encode($data['languages']);
        }

        return $data;
    }

    public function setAttribute($key, $value)
    {
        if (isset(self::TEXT_CUTS[$key]) && ($value === null || is_string($value))) {
            [$mode, $limit] = self::TEXT_CUTS[$key];
            $value = TextCut::{$mode}($value, $limit);
        }

        return parent::setAttribute($key, $value);
    }
}
