<?php

namespace App\Http\Requests\Events;

use Illuminate\Contracts\Validation\Validator;
use Knuckles\Scribe\Attributes\BodyParam;

#[BodyParam('scores', 'object', 'Scores keyed by Attendee id, then by Score Type slug. Every Attendee in the Game must be present with a value for every submitted Score Type, each a number of up to two decimal places. Derived Score Types are rejected.', required: true, example: ['1' => ['victory-points' => 85], '2' => ['victory-points' => 70]])]
class UpdateGameResultRequest extends GameResultRequest
{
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
