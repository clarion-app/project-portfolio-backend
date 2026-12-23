<?php

namespace ClarionApp\ProjectPortfolio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of a save or a Test of the analysis model choice:
 * `{ "server_id", "model" }`. It has no validation rules of its own: the
 * refusals are decided by `AnalysisSettings::refusal()` in the fixed
 * refusal order (the assistant being unavailable comes before an invalid body), and
 * each answers exactly `{ "reason", "message" }`.
 */
class AnalysisModelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [];
    }

    /** The raw `server_id`, whatever its type. */
    public function serverId(): mixed
    {
        return $this->input('server_id');
    }

    /**
     * The raw `model`, whatever its type. Not named `model()`: Laravel 13's
     * `FormRequest` declares `model($key, $modelClass, $callback)`, and a
     * method of that name here would fail to load there.
     */
    public function requestedModel(): mixed
    {
        return $this->input('model');
    }
}
