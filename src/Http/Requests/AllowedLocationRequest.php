<?php

namespace ClarionApp\ProjectPortfolio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The body of an add to the allowed locations:
 * `{ "path": string, "confirm_whole_disk"?: boolean }`. It has no
 * validation rules of its own: the writer decides the refusals in their
 * fixed order, and each answers exactly `{ "reason", "message" }`.
 *
 * The path is read from the raw JSON body, because the application's
 * global middleware trims strings (tabs and newlines included) and turns
 * an empty string into null before a controller sees them. Only U+0020
 * spaces may be trimmed from a path, and a tab or newline must be refused,
 * so the value is taken exactly as sent.
 */
class AllowedLocationRequest extends FormRequest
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

    /** The raw `path`, whatever its type; null when the body is not a JSON object holding one. */
    public function locationPath(): mixed
    {
        if (! $this->isJson()) {
            return $this->input('path');
        }

        $body = $this->rawBody();

        return $body['path'] ?? null;
    }

    /** True only for a JSON `true`. */
    public function confirmWholeDisk(): bool
    {
        $value = $this->isJson() ? ($this->rawBody()['confirm_whole_disk'] ?? null) : $this->input('confirm_whole_disk');

        return $value === true;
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
