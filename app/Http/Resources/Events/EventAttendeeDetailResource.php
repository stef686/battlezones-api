<?php

namespace App\Http\Resources\Events;

use App\Enums\CustomFieldType;
use App\Enums\RoundStatus;
use App\Http\Resources\Events\Concerns\SerialisesAttendeeMembers;
use App\Models\EventAttendee;
use App\Models\EventCustomFieldResponse;
use App\Models\Game;
use App\Models\GameScore;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EventAttendee
 */
class EventAttendeeDetailResource extends JsonResource
{
    use SerialisesAttendeeMembers;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->displayName(),
            'allegiance' => $this->allegiance?->value,
            'avatar' => $this->avatarUrl(),
            // Allegiance is a pairing constraint, so it stops being editable
            // the moment Games depend on it. Sent rather than inferred so the
            // form can close the field instead of letting a Player choose and
            // then be refused.
            'allegiance_locked' => $this->event->hasLiveRound(),
            // Whether this team is in any Game, Draft Rounds included: the
            // line between deleting it and dropping it. Read off the Games
            // already loaded below, so it costs nothing.
            'has_been_paired' => $this->games->isNotEmpty(),
            'dropped_at' => $this->dropped_at?->toIso8601ZuluString(),
            // A Drop leaves a Draft Round that already pairs the team as it
            // is, so the Organiser dropping them is told before they do it.
            'paired_in_draft_round' => $this->games->contains(
                fn (Game $game): bool => $game->round->status === RoundStatus::Draft,
            ),
            'undrop_pairs_draft_round' => $this->undropPairsDraftRound(),
            'members' => $this->serialiseMembers($this->resource, withArmyList: true, withClubs: true, withInviteState: true),
            'checked_in_at' => $this->checked_in_at?->toIso8601ZuluString(),
            // Whether this army is on the display table, and the number it
            // sits under. Neither is a vote, and neither is secret.
            'painting_entered' => (bool) $this->painting_entered,
            'display_number' => $this->display_number,
            'custom_field_responses' => $this->customFieldResponses
                ->sortBy(fn (EventCustomFieldResponse $response): int => $response->field->display_order)
                ->values()
                ->map(fn (EventCustomFieldResponse $response): array => [
                    'id' => $response->field->id,
                    'name' => $response->field->name,
                    'type' => $response->field->type->value,
                    'value' => $this->interpretValue($response),
                ])
                ->all(),
            'games' => $this->games
                ->sortBy(fn (Game $game): int => $game->round->number)
                ->values()
                ->map(fn (Game $game): array => [
                    'id' => $game->id,
                    'round_number' => $game->round->number,
                    'table_number' => $game->table_number,
                    'is_bye' => $game->is_bye,
                    'scores' => $game->scores
                        ->where('event_attendee_id', $this->id)
                        ->mapWithKeys(fn (GameScore $score) => [$score->scoreType->slug => $score->value])
                        ->toArray(),
                    'opponents' => $game->attendees
                        ->reject(fn (EventAttendee $a): bool => $a->id === $this->id)
                        ->values()
                        ->map(fn (EventAttendee $a): array => [
                            'id' => $a->id,
                            'name' => $a->displayName(),
                        ])->all(),
                ])->all(),
        ];
    }

    private function interpretValue(EventCustomFieldResponse $response): string|int|bool|null
    {
        if ($response->value === null) {
            return null;
        }

        return match ($response->field->type) {
            CustomFieldType::Checkbox => filter_var($response->value, FILTER_VALIDATE_BOOLEAN),
            CustomFieldType::Number => (int) $response->value,
            default => $response->value,
        };
    }

    /**
     * Whether undropping this team pairs a Draft Round again to put it back:
     * a Dropped Knockout team that went through from its last Game, whose
     * next Round is a Draft. Sent so the screen says so only where it is
     * true, and not to a team that was knocked out and had no place to lose.
     */
    private function undropPairsDraftRound(): bool
    {
        if (! $this->isDropped()) {
            return false;
        }

        $number = $this->nextKnockoutRoundNumber();

        return $number !== null && $this->event->rounds()
            ->where('number', $number)
            ->where('status', RoundStatus::Draft)
            ->exists();
    }
}
