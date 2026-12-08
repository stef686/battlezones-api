<?php

namespace App\Http\Requests\Events;

use App\Models\Event;
use App\Models\Game;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Knuckles\Scribe\Attributes\BodyParam;

/**
 * Who an Organiser names to go through from a level Knockout Game: one of the
 * two who played it, and not one who has since Dropped, who would go through
 * as nobody and knock out the one still playing.
 */
#[BodyParam('attendee_id', 'integer', 'The Attendee who goes through: one of the two in the Game, and not one who has dropped.', required: true, example: 9)]
class UpdateGameAdvancingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->event()->isOrganisedBy($this->user());
    }

    protected function prepareForValidation(): void
    {
        abort_unless($this->game()->round->event_id === $this->event()->getKey(), 404);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'attendee_id' => [
                'required',
                'integer',
                Rule::in($this->game()->attendees()->pluck('event_attendees.id')->all()),
                Rule::notIn($this->game()->attendees()->whereNotNull('dropped_at')->pluck('event_attendees.id')->all()),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'attendee_id.in' => 'Choose one of the two who played this game.',
            'attendee_id.not_in' => 'They have dropped, so they cannot go through.',
        ];
    }

    /**
     * Empty when route model binding has not run, which only happens where the
     * docs generator instantiates this request outside a real request cycle.
     */
    public function event(): Event
    {
        $event = $this->route('event');

        return $event instanceof Event ? $event : new Event();
    }

    /**
     * Empty when route model binding has not run, which only happens where the
     * docs generator instantiates this request outside a real request cycle.
     */
    public function game(): Game
    {
        $game = $this->route('game');

        return $game instanceof Game ? $game : new Game();
    }
}
