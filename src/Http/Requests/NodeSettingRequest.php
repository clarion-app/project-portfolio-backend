<?php

namespace ClarionApp\ProjectPortfolio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of a save of one node setting: `{ "value": … }`. It has no
 * validation rules of its own: the writer decides the refusal, and it
 * answers exactly `{ "reason", "message" }`.
 *
 * The value is read from the raw JSON body, because the application's
 * global middleware trims strings and turns an empty string into null
 * before a controller sees them; " 5", "5\t" and "" must be refused, so
 * the value is taken exactly as sent.
 */
class NodeSettingRequest extends FormRequest
{
    /** @var array<mixed>|null */
    private ?array $raw = null;

    private bool $decoded = false;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [];
    }

    /** The raw `value`, whatever its type; null when the body is not a JSON object holding one. */
    public function settingValue(): mixed
    {
        if (! $this->isJson()) {
            return $this->input('value');
        }

        return $this->rawBody()['value'] ?? null;
    }

    /** @return array<mixed> the body as sent, or [] when it is not a JSON object or array */
    private function rawBody(): array
    {
        if (! $this->decoded) {
            $decoded = json_decode((string) $this->getContent(), true);
            $this->raw = is_array($decoded) ? $decoded : null;
            $this->decoded = true;
        }

        return $this->raw ?? [];
    }
}
