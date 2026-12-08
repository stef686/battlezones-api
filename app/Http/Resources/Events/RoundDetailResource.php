<?php

namespace App\Http\Resources\Events;

use App\Enums\RoundStatus;
use App\Http\Resources\Events\Concerns\SerialisesAttendeeMembers;
use App\Http\Resources\Events\Concerns\SerialisesScoreTypes;
use App\Models\EventAttendee;
use App\Models\Game;
use App\Models\GameScore;
use App\Models\Round;
use App\Queries\EventStandingsQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Round
 */
class RoundDetailResource extends JsonResource
{
    use SerialisesAttendeeMembers;
    use SerialisesScoreTypes;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Whether a Game repeats a pairing is an Organiser's business: it is
        // what they check before publishing a Draft, and a Player reading that
        // their table is a rematch learns something about how the field was
        // paired that they were never meant to be told. Non-organisers are not
        // sent the key at all, rather than sent a false — and the five-way
        // self-join behind it is not run for them either, nor for a format
        // where meeting again is the plan rather than a problem.
        $isOrganiser = $this->event->isOrganisedBy($request->user('sanctum'));
        $rematches = $isOrganiser && $this->event->pairing_format->flagsRematches() ? $this->rematchGameIds() : [];

        $scoreTypes = $this->orderedScoreTypes($this->event);

        $places = $isOrganiser ? $this->standingPlaces() : null;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'name' => $this->name,
            'status' => $this->status->value,
            'score_types' => $this->serialiseScoreTypes(
                $scoreTypes,
                $this->event->primaryScoreType($scoreTypes),
            ),
            'games' => $this->games->map(function (Game $game) use ($isOrganiser, $rematches, $scoreTypes, $places): array {
                $scoresByAttendee = $game->scores
                    ->groupBy('event_attendee_id')
                    ->map(fn ($scores) => $scores->mapWithKeys(
                        fn (GameScore $score) => [$score->scoreType->slug => $score->value]
                    ));

                $winner = $game->winningAttendeeId($scoreTypes);

                return [
                    'id' => $game->id,
                    'table_number' => $game->table_number,
                    'is_bye' => $game->is_bye,
                    'is_rematch' => $this->when($isOrganiser, fn (): bool => isset($rematches[$game->id])),
                    // Which tables are still playing is what holds up the next
                    // Round, so an Organiser reviewing a Round can see it here
                    // rather than opening every Game in turn.
                    'result' => [
                        'submitted_at' => $game->submitted_at?->toIso8601ZuluString(),
                        'is_flagged' => $game->openResultFlag !== null,
                    ],
                    'attendees' => $game->attendees->map(fn (EventAttendee $attendee): array => [
                        // Where each Attendee stands, for an Organiser checking
                        // that a Swiss Draft keeps equal scores together. Sent
                        // whether or not the Standings are public: they are
                        // hidden from Players, not from who pairs the Round.
                        'standing' => $this->when($places !== null && isset($places['positions'][$attendee->id]), fn (): array => [
                            'position' => $places['positions'][$attendee->id],
                            'is_shared' => ($places['holders'][$places['positions'][$attendee->id]] ?? 0) > 1,
                        ]),
                        'id' => $attendee->id,
                        'name' => $attendee->displayName(),
                        'avatar' => $attendee->avatarUrl(),
                        // Decided here rather than left to the client, which
                        // would have to be told each Score Type's ranking
                        // order and sort direction to work out the same thing.
                        'is_winner' => $attendee->id === $winner,
                        // The review screen has to be able to see at a glance
                        // that every Game is opposed.
                        'allegiance' => $attendee->allegiance?->value,
                        'members' => $this->serialiseMembers($attendee),
                        'scores' => $scoresByAttendee->get($attendee->id, collect())->toArray(),
                    ])->all(),
                ];
            })->all(),
        ];
    }

    /**
     * Every Attendee's place and how many share each, or null where the Round
     * says nothing by them: anything but a Swiss Draft, and Round 1, where
     * nobody has played and everyone would read as joint first.
     *
     * @return array{positions: array<int, int>, holders: array<int, int>}|null
     */
    private function standingPlaces(): ?array
    {
        if ($this->status !== RoundStatus::Draft || $this->number <= 1 || ! $this->event->pairing_format->pairsFromStandings()) {
            return null;
        }

        $positions = EventStandingsQuery::forEvent($this->event)->positions();

        return ['positions' => $positions, 'holders' => array_count_values($positions)];
    }
}
