<?php

namespace ClarionApp\ProjectPortfolio\Http\Requests;

use ClarionApp\ProjectPortfolio\Portfolio\PathRefusal;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * The add's request-level `invalid` rule (contracts/api.md): `path` required,
 * a string, absolute, no NUL and no longer than 4,096 bytes. A failure
 * answers `422 { "reason": "invalid", "message": … }` — never Laravel's
 * default error bag. The remaining refusals (node id, roots, containment, …)
 * are decided by PathChecks and ProjectAdder after validation passes.
 */
class AddProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list> */
    public function rules(): array
    {
        return [
            'path' => [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || $value === '' || $value[0] !== '/') {
                        $fail('invalid');

                        return;
                    }
                    if (str_contains($value, "\0")) {
                        $fail('invalid');

                        return;
                    }
                    if (strlen($value) > 4096) {
                        $fail('invalid');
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
            'reason'  => PathRefusal::Invalid->value,
            'message' => PathRefusal::Invalid->message(),
        ], 422);
    }
}
