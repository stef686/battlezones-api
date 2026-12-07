<?php

namespace App\Http\Requests\Events;

use App\Models\Event;
use App\Models\EventScoreType;
use App\Models\Game;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Shared shape of a Game result write, whether a Player submits it or an
 * Organiser corrects it: scores keyed by Attendee, never derived Score Types.
 */
abstract class GameResultRequest extends FormRequest
{
    /**
     * A score is held to two decimal places, as `game_scores.value` stores it:
     * a third would be rounded on write, storing a different number from the
     * one submitted.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'scores' => ['required', 'array'],
            'scores.*' => ['required', 'array'],
            'scores.*.*' => ['required', 'numeric', 'decimal:0,2'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'scores.*.*.decimal' => 'Scores can have at most two decimal places.',
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validateScores($validator),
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

    /**
     * The Event's Score Types, keyed by slug.
     *
     * @return Collection<string, EventScoreType>
     */
    public function scoreTypes(): Collection
    {
        return $this->event()->scoreTypes()->get()->keyBy('slug');
    }

    /**
     * The submitted scores translated to the shape `StoreGameScores` takes.
     *
     * @return array<int, array<int, numeric-string|int|float>>
     */
    public function scoresByAttendeeId(): array
    {
        $scoreTypeIds = $this->scoreTypes()->map(fn (EventScoreType $scoreType): int => $scoreType->getKey());

        /** @var array<int|string, array<string, numeric-string|int|float>> $submitted */
        $submitted = $this->array('scores');

        return collect($submitted)
            ->mapWithKeys(fn (array $scores, int|string $attendeeId): array => [
                (int) $attendeeId => collect($scores)
                    ->mapWithKeys(fn (int|float|string $value, string $slug): array => [$scoreTypeIds->get($slug) => $value])
                    ->all(),
            ])
            ->all();
    }

    /**
     * The Result is still whole against the Event's columns as they stand.
     *
     * Validation reads the columns before the write's transaction opens. A
     * writer that holds the Event's row lock calls this again inside it, so a
     * column changed in between is caught rather than written around.
     *
     * @throws ValidationException
     */
    public function ensureStillWhole(): void
    {
        $problems = $this->wholenessProblems();

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
    }

    private function validateScores(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        foreach ($this->wholenessProblems() as $key => $messages) {
            foreach ($messages as $message) {
                $validator->errors()->add($key, $message);
            }
        }
    }

    /**
     * A Result is whole or absent: a value for every submitted Score Type,
     * for every Attendee in the Game. A partial write is a half-recorded Game
     * rather than a smaller version of a valid one, and would leave derived
     * scores with nothing to be worked out from.
     *
     * @return array<string, list<string>>
     */
    private function wholenessProblems(): array
    {
        $problems = [];
        $add = function (string $key, string $message) use (&$problems): void {
            $problems[$key][] = $message;
        };

        $scoreTypes = $this->scoreTypes();
        $submittedScoreTypes = $scoreTypes->reject(fn (EventScoreType $scoreType): bool => $scoreType->is_derived);
        $submitted = $this->array('scores');

        $attendeeIds = $this->game()->attendees()->pluck('event_attendees.id')
            ->map(fn (int $id): int => $id)
            ->sort()
            ->values();

        $submittedIds = collect(array_keys($submitted))
            ->map(fn (int|string $id): int => (int) $id)
            ->sort()
            ->values();

        if ($submittedIds->all() !== $attendeeIds->all()) {
            $add('scores', 'Scores must be submitted for every attendee in this game.');

            return $problems;
        }

        foreach ($submitted as $attendeeId => $scores) {
            foreach (array_keys($scores) as $slug) {
                $scoreType = $scoreTypes->get($slug);

                if (! $scoreType instanceof EventScoreType) {
                    $add("scores.{$attendeeId}.{$slug}", 'This event has no such score type.');

                    continue;
                }

                if ($scoreType->is_derived) {
                    $add("scores.{$attendeeId}.{$slug}", "{$scoreType->name} is calculated from the submitted scores and cannot be supplied.");
                }
            }

            foreach ($submittedScoreTypes as $slug => $scoreType) {
                if (! array_key_exists($slug, $scores)) {
                    $add("scores.{$attendeeId}.{$slug}", "Enter {$scoreType->name} for every team.");
                }
            }
        }

        return $problems;
    }
}
