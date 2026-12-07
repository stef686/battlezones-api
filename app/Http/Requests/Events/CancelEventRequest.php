<?php

namespace App\Http\Requests\Events;

use App\Models\Event;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Knuckles\Scribe\Attributes\BodyParam;

#[BodyParam('reason', 'string', 'Why the Event was called off, shown to everyone who opens it. Up to 500 characters.', required: false, example: 'The venue flooded.')]
class CancelEventRequest extends FormRequest
{
    /**
     * An Event the reader may not see answers 404, as reading it does: a 403
     * would confirm it exists.
     */
    protected function prepareForValidation(): void
    {
        abort_unless($this->event()->isVisibleTo($this->user()), 404);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('cancel', $this->event()) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
    }

    public function event(): Event
    {
        $event = $this->route('event');

        return $event instanceof Event ? $event : new Event();
    }
}
