<?php

namespace App\Http\Requests\Events;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;
use Knuckles\Scribe\Attributes\BodyParam;

#[BodyParam('scores', 'object', 'Scores keyed by Attendee id, then by Score Type slug. Every Attendee in the Game must be present with a value for every submitted Score Type, each a number of up to two decimal places. Derived Score Types are rejected.', required: true, example: ['1' => ['victory-points' => 85], '2' => ['victory-points' => 70]])]
#[BodyParam('advancing_attendee_id', 'integer', 'Knockout only: who goes through should the corrected result be level on every ranked Score Type. One of the two in the Game, not one who has dropped. Ignored where the result decides the Game. Needed to correct a Game to level while the next Round is a Draft.', required: false, example: 9)]
class UpdateGameResultRequest extends GameResultRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $attendees = $this->game()->attendees();

        return [
            ...parent::rules(),
            'advancing_attendee_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::in((clone $attendees)->pluck('event_attendees.id')->all()),
                Rule::notIn((clone $attendees)->whereNotNull('dropped_at')->pluck('event_attendees.id')->all()),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'advancing_attendee_id.in' => 'Choose one of the two who played this game.',
            'advancing_attendee_id.not_in' => 'They have dropped, so they cannot go through.',
        ];
    }

    public function advancingAttendeeId(): ?int
    {
        $id = $this->validated('advancing_attendee_id');

        return $id === null ? null : (int) $id;
    }

    protected function prepareForValidation(): void
    {
        abort_unless($this->game()->round->event_id === $this->event()->getKey(), 404);
    }

    /**
     * Organisers correct results at any point, in any Round.
     *
     * An Organiser who is also competing may correct their own Game: blocking
     * it sounds principled, but leaves the only person present with the power
     * to fix a wrong score unable to use it. The edit is attributed instead.
     */
    public function authorize(): bool
    {
        return $this->event()->isOrganisedBy($this->user());
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->ensureGameHasResult($validator),
            ...parent::after(),
        ];
    }

    /**
     * A Correction changes a Result, so there has to be one. A first entry is a
     * submission, whoever makes it: scores written here without one would
     * leave the Game open to Players, whose submission would then overwrite
     * them, and give the Players nothing to flag.
     */
    private function ensureGameHasResult(Validator $validator): void
    {
        if (! $this->game()->hasResult()) {
            $validator->errors()->add('game', 'There is no result on this game to correct.');
        }
    }
}
