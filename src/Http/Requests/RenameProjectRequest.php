<?php

namespace ClarionApp\ProjectPortfolio\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * The rename's rule (contracts/api.md): `name` is required and non-empty
 * after trimming (FR-007). A failure answers `422` — never Laravel's default
 * error bag. The name is trimmed, and cut to 120 by the model on save.
 */
class RenameProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list> */
    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || trim($value) === '') {
                        $fail('name is empty after trimming');
                    }
                },
            ],
        ];
    }

    public function failedValidation(Validator $validator): void
    {
        throw new ValidationException($validator, $this->invalidResponse());
    }

    protected function invalidResponse(): JsonResponse
    {
        return response()->json([
            'reason'  => 'invalid',
            'message' => 'Enter a name for the project.',
        ], 422);
    }
}
