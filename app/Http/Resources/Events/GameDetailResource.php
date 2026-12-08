<?php

namespace App\Http\Resources\Events;

use App\Enums\PairingFormat;
use App\Http\Resources\Events\Concerns\SerialisesAttendeeMembers;
use App\Http\Resources\Events\Concerns\SerialisesScoreTypes;
use App\Models\EventAttendee;
use App\Models\EventScoreType;
use App\Models\Game;
use App\Models\GameScore;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Game
 */
class GameDetailResource extends JsonResource
{
    use SerialisesAttendeeMembers;
    use SerialisesScoreTypes;

    /**
     * What a Game must have loaded to be drawn without a query per row, for
     * every endpoint that answers with one.
     */
    public const RELATIONS = [
        'round.event.scoreTypes',
        'attendees.memberships.user',
        'attendees.memberships.faction',
        'scores.scoreType',
        'submittedBy',
        'editedBy',
        'openResultFlag.flaggedBy',
    ];

    /**
     * `result.flag` is sent to the Event's Organisers only. That a Game is
     * flagged is everybody's business, but what the flag says is between its
     * Player and the Organisers, and My game answers in this shape to Players.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $scoresByAttendee = $this->scores
            ->groupBy('event_attendee_id')
            ->map(fn ($scores) => $scores->mapWithKeys(
                fn (GameScore $score) => [$score->scoreType->slug => $score->value]
            ));

        $scoreTypes = $this->orderedScoreTypes($this->round->event);
        $winner = $this->winningAttendeeId($scoreTypes);

        return [
            'id' => $this->id,
            'table_number' => $this->table_number,
            'is_bye' => $this->is_bye,
            'round' => [
                'id' => $this->round->id,
                'number' => $this->round->number,
                'name' => $this->round->name,
                'status' => $this->round->status->value,
            ],
            'score_types' => $this->serialiseScoreTypes(
                $scoreTypes,
                $this->round->event->primaryScoreType($scoreTypes),
            ),
            'result' => [
                'submitted_at' => $this->submitted_at?->toIso8601String(),
                'submitted_by' => $this->whenLoaded('submittedBy', fn (): ?array => $this->submittedBy === null ? null : [
                    'id' => $this->submittedBy->id,
                    'name' => $this->submittedBy->name,
                ]),
                'edited_at' => $this->edited_at?->toIso8601String(),
                'edited_by' => $this->whenLoaded('editedBy', fn (): ?array => $this->editedBy === null ? null : [
                    'id' => $this->editedBy->id,
                    'name' => $this->editedBy->name,
                ]),
                'is_flagged' => $this->openResultFlag !== null,
                'flag' => $this->when(
                    $this->round->event->isOrganisedBy($request->user('sanctum')),
                    fn (): ?array => $this->openResultFlag === null ? null : [
                        'reason' => $this->openResultFlag->reason,
                        'flagged_by' => [
                            'id' => $this->openResultFlag->flaggedBy->id,
                            'name' => $this->openResultFlag->flaggedBy->name,
                        ],
                        'flagged_at' => $this->openResultFlag->created_at?->toIso8601String(),
                    ],
                ),
            ],
            'advancing' => $this->advancing($scoreTypes),
            'attendees' => $this->attendees->map(fn (EventAttendee $attendee): array => [
                'id' => $attendee->id,
                'name' => $attendee->displayName(),
                'avatar' => $attendee->avatarUrl(),
                // Decided here rather than left to the client, which would
                // have to be told each Score Type's ranking order and sort
                // direction to work out the same thing.
                'is_winner' => $attendee->id === $winner,
                'members' => $this->serialiseMembers($attendee, withArmyList: true),
                'scores' => $scoresByAttendee->get($attendee->id, collect())->toArray(),
            ])->all(),
        ];
    }

    /**
     * Who goes through from a Knockout Game, null in any other format.
     *
     * `needs_choice` marks a played Game level on every ranked Score Type,
     * which an Organiser settles by naming `attendee_id`; until they do it is
     * null and the next Round waits. `is_choice_open` says the choice can
     * still be made or changed: until the next Round goes Live or has results,
     * a Draft one being paired again to follow it.
     *
     * @param  Collection<int, EventScoreType>  $scoreTypes
     * @return array{attendee_id: int|null, needs_choice: bool, is_choice_open: bool}|null
     */
    private function advancing(Collection $scoreTypes): ?array
    {
        $event = $this->round->event;

        if ($event->pairing_format !== PairingFormat::Knockout) {
            return null;
        }

        $needsChoice = $this->isLevel($scoreTypes);

        return [
            'attendee_id' => $this->goesThroughId($scoreTypes),
            'needs_choice' => $needsChoice,
            'is_choice_open' => $needsChoice && $this->nextRoundCanFollow(),
        ];
    }

    /**
     * Whether the next Round, if paired, could still be paired again to
     * follow a change of who went through: a Draft with no results.
     */
    private function nextRoundCanFollow(): bool
    {
        $nextRound = $this->round->event->rounds()->where('number', $this->round->number + 1)->first();

        return $nextRound === null || ($nextRound->isDraft() && ! $nextRound->hasResults());
    }
}
