<?php

namespace App\Http\Requests\Events;

use Illuminate\Database\Eloquent\Builder;
use Knuckles\Scribe\Attributes\BodyParam;

#[BodyParam('scores', 'object', 'Scores keyed by Attendee id, then by Score Type slug. Every Attendee in the Game must be present with a value for every submitted Score Type, each a number of up to two decimal places. Derived Score Types are rejected.', required: true, example: ['1' => ['victory-points' => 85], '2' => ['victory-points' => 70]])]
class SubmitGameResultRequest extends GameResultRequest
{
    /**
     * A Game only exists to its Players once its Round is Live, so anything
     * earlier is hidden rather than refused. A Bye has no opponent to agree
     * its scores with, so only an Organiser enters them.
     */
    protected function prepareForValidation(): void
    {
        $event = $this->event();
        $game = $this->game();

        abort_unless($event->status->hasRoundsVisible(), 404);
        abort_unless($game->round->event_id === $event->getKey(), 404);
        abort_unless($game->round->isLive(), 404);

        abort_if($game->is_bye && ! $event->isOrganisedBy($this->user()), 403, 'An organiser enters the result for a bye.');
    }

    /**
     * Submission is one act whoever does it: either Player in the Game, or an
     * Organiser of the Event entering the first Result on their behalf.
     */
    public function authorize(): bool
    {
        if ($this->event()->isOrganisedBy($this->user())) {
            return true;
        }

        return $this->game()->attendees()
            ->whereHas('memberships', fn (Builder $query) => $query->where('user_id', $this->user()->getKey()))
            ->exists();
    }
}
