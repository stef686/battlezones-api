<?php

namespace App\Actions\Events;

use App\Models\EventAttendee;
use App\Models\EventScoreType;
use App\Models\Game;
use App\Models\GameScore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class StoreGameScores
{
    /**
     * @param  array<int, array<int, numeric-string|int|float>>  $scoresByAttendee  [attendee_id => [score_type_id => value]]
     */
    public function execute(Game $game, array $scoresByAttendee): void
    {
        $event = $game->round->event;
        $scoreTypes = $event->scoreTypes()->get()->keyBy('id');

        $derivedIds = $scoreTypes->filter(fn (EventScoreType $st) => $st->is_derived)->keys();

        foreach ($scoresByAttendee as $attendeeId => $scores) {
            $suppliedDerived = $derivedIds->intersect(array_keys($scores));

            if ($suppliedDerived->isNotEmpty()) {
                throw new InvalidArgumentException('Cannot supply values for derived score types');
            }

            foreach ($scores as $scoreTypeId => $value) {
                GameScore::updateOrCreate(
                    [
                        'game_id' => $game->id,
                        'event_attendee_id' => $attendeeId,
                        'event_score_type_id' => $scoreTypeId,
                    ],
                    ['value' => $value],
                );
            }
        }

        $this->computeDerivedScores($game, $scoresByAttendee, $scoreTypes);
    }

    /**
     * @param  Collection<int, EventScoreType>  $scoreTypes
     */
    private function computeDerivedScores(Game $game, array $scoresByAttendee, $scoreTypes): void
    {
        $derivedTypes = $scoreTypes->filter(fn (EventScoreType $st) => $st->is_derived && $st->win_points !== null);

        if ($derivedTypes->isEmpty()) {
            return;
        }

        $submittedTypes = $scoreTypes->filter(fn (EventScoreType $st) => ! $st->is_derived);
        $primarySubmitted = $submittedTypes->sortBy('display_order')->first();

        if (! $primarySubmitted) {
            return;
        }

        $attendeeIds = array_keys($scoresByAttendee);

        if ($game->is_bye) {
            $this->awardByeWin($game);

            return;
        }

        if (count($attendeeIds) !== 2) {
            return;
        }

        $scores = [];
        foreach ($attendeeIds as $attendeeId) {
            $scores[$attendeeId] = GameScore::query()
                ->where('game_id', $game->id)
                ->where('event_attendee_id', $attendeeId)
                ->where('event_score_type_id', $primarySubmitted->id)
                ->value('value');
        }

        [$a, $b] = $attendeeIds;

        foreach ($derivedTypes as $derivedType) {
            $aPoints = $this->resolveMatchPoints($scores[$a], $scores[$b], $derivedType);
            $bPoints = $this->resolveMatchPoints($scores[$b], $scores[$a], $derivedType);

            foreach ([[$a, $aPoints], [$b, $bPoints]] as [$attendeeId, $points]) {
                GameScore::updateOrCreate(
                    [
                        'game_id' => $game->id,
                        'event_attendee_id' => $attendeeId,
                        'event_score_type_id' => $derivedType->id,
                    ],
                    ['value' => $points],
                );
            }
        }
    }

    /**
     * Award a Bye its win.
     *
     * There is no opponent to compare against, so the Match Points come from
     * `is_bye` rather than from two scores. This runs when the Bye is paired
     * rather than waiting on an Organiser: the win is a fact of the draw, and
     * an Attendee should not sit below their true position in the Standings
     * until someone remembers to type their Victory Points in.
     *
     * Awarded once and never rewritten: an Organiser entering a Bye's Victory
     * Points comes back through `execute()`, and this must not undo whatever
     * the derived rows already hold.
     */
    public function awardByeWin(Game $game): void
    {
        $derivedTypes = $game->round->event->scoreTypes()
            ->where('is_derived', true)
            ->whereNotNull('win_points')
            ->get();

        foreach ($game->attendees()->pluck('event_attendees.id') as $attendeeId) {
            foreach ($derivedTypes as $derivedType) {
                GameScore::firstOrCreate(
                    [
                        'game_id' => $game->id,
                        'event_attendee_id' => $attendeeId,
                        'event_score_type_id' => $derivedType->id,
                    ],
                    ['value' => $derivedType->win_points],
                );
            }
        }
    }

    /**
     * Work a newly added derived column out for every Game that already has
     * one: each Bye, which takes its win, and each Game with a Result, by the
     * same comparison a submission makes. Without this, a column added after
     * Round 1 would rank the Standings on totals from part of the Event.
     *
     * One read of the Games and one of the scores compared, however many
     * Games the Event has, and one write.
     */
    public function backfillDerived(EventScoreType $derived): void
    {
        if (! $derived->is_derived || $derived->win_points === null) {
            return;
        }

        $event = $derived->event;

        $compared = $event->scoreTypes()
            ->where('is_derived', false)
            ->orderBy('display_order')
            ->first();

        $games = Game::query()
            ->whereIn('round_id', $event->rounds()->select('id'))
            ->where(fn (Builder $query) => $query->where('is_bye', true)->orWhereNotNull('submitted_at'))
            ->with('attendees')
            ->get();

        $comparedScores = $compared === null
            ? collect()
            : GameScore::query()
                ->where('event_score_type_id', $compared->getKey())
                ->whereIn('game_id', $games->modelKeys())
                ->get()
                ->groupBy('game_id');

        $now = now();
        $rows = [];

        foreach ($games as $game) {
            $points = $game->is_bye
                ? $game->attendees->mapWithKeys(fn (EventAttendee $attendee): array => [$attendee->id => $derived->win_points])->all()
                : $this->pointsOf($comparedScores->get($game->id, collect())->pluck('value', 'event_attendee_id')->all(), $derived);

            foreach ($points as $attendeeId => $value) {
                $rows[] = [
                    'game_id' => $game->id,
                    'event_attendee_id' => $attendeeId,
                    'event_score_type_id' => $derived->getKey(),
                    'value' => $value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            GameScore::query()->upsert($rows, ['game_id', 'event_attendee_id', 'event_score_type_id'], ['value', 'updated_at']);
        }
    }

    /**
     * What each side of a two-team Game earns on a derived column, from the
     * scores compared; nothing where there are not exactly two.
     *
     * @param  array<int, string>  $scores  [attendee_id => value]
     * @return array<int, string>
     */
    private function pointsOf(array $scores, EventScoreType $derived): array
    {
        if (count($scores) !== 2) {
            return [];
        }

        [$a, $b] = array_keys($scores);

        return [
            $a => $this->resolveMatchPoints($scores[$a], $scores[$b], $derived),
            $b => $this->resolveMatchPoints($scores[$b], $scores[$a], $derived),
        ];
    }

    private function resolveMatchPoints(string $myScore, string $theirScore, EventScoreType $type): string
    {
        return match (true) {
            bccomp($myScore, $theirScore, 2) > 0 => $type->win_points,
            bccomp($myScore, $theirScore, 2) === 0 => $type->draw_points,
            default => $type->loss_points,
        };
    }
}
