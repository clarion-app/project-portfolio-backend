<?php

namespace ClarionApp\ProjectPortfolio\Http\Resources;

use ClarionApp\ProjectPortfolio\Models\ChangeNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A change note as the API shows it: its text (plain text, never
 * interpreted), when it was written, the period it covers, the model that
 * wrote it and what kind of change it describes.
 */
class ChangeNoteResource extends JsonResource
{
    /** @return array<string, mixed> exactly the API's keys, in order */
    public function toArray(Request $request): array
    {
        return self::shape($this->resource);
    }

    /** @return array{id: string, text: string, written_at: ?string, period_start: ?string, period_end: ?string, model: string, change_kind: string} */
    public static function shape(ChangeNote $note): array
    {
        return [
            'id'           => (string) $note->id,
            'text'         => (string) $note->text,
            'written_at'   => $note->written_at?->toIso8601String(),
            'period_start' => $note->period_start?->toIso8601String(),
            'period_end'   => $note->period_end?->toIso8601String(),
            'model'        => (string) $note->model,
            'change_kind'  => (string) $note->change_kind,
        ];
    }
}
