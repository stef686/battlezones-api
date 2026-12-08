<?php

namespace App\Http\Resources\Events;

use App\Models\Round;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Round
 */
class RoundResource extends JsonResource
{
    /**
     * `is_current` reads the Round's Event, which works out its current Round
     * once per instance: a caller listing several Rounds sets the one Event
     * on each, so the answer is found once, not once per Round.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'name' => $this->name,
            'status' => $this->status->value,
            'is_current' => $this->resource->is($this->event->currentRound()),
        ];
    }
}
