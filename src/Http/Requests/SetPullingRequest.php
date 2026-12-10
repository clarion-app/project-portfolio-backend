<?php

namespace ClarionApp\ProjectPortfolio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The pull switch's body: `enabled` is required and boolean. A failure
 * answers 422 with Laravel's validation body.
 */
class SetPullingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
        ];
    }
}
