<?php

namespace App\Http\Requests\Events;

use App\Models\Event;
use App\Models\Game;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Knuckles\Scribe\Attributes\BodyParam;

#[BodyParam('attendee_id', 'integer', 'The Attendee who goes through: one of the two in the Game.', required: true, example: 9)]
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
