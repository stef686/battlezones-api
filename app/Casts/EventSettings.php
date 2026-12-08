<?php

namespace App\Casts;

use App\Enums\PairingFormat;
use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use InvalidArgumentException;

/**
 * Behavioural settings for an Event.
 *
 * Values live in a single JSON column rather than a column each, but are read
 * and written through typed properties so the pairing and voting code cannot
 * silently disable a rule with a mistyped key.
 */
class EventSettings implements Castable
{
    public function __construct(
        public readonly bool $requiresOpposedAllegiance = false,
        public readonly ?int $roundCount = null,
        public readonly bool $standingsVisible = false,
        /**
         * Whether a Random Event pairs without a Rematch while any pairing
         * avoids one. On unless an Organiser turns it off, and for every
         * Event stored before it existed. Read only by Random: Swiss avoids
         * Rematches by its nature, and a Round Robin or Knockout cannot make
         * one by construction.
         */
        public readonly bool $avoidsRematches = true,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function fromArray(array $attributes): self
    {
        $unknown = array_diff(array_keys($attributes), array_keys(self::defaults()));

        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'Unknown event setting(s): '.implode(', ', $unknown)
            );
        }

        return new self(
            requiresOpposedAllegiance: (bool) ($attributes['requires_opposed_allegiance'] ?? false),
            roundCount: isset($attributes['round_count']) ? (int) $attributes['round_count'] : null,
            standingsVisible: (bool) ($attributes['standings_visible'] ?? false),
            avoidsRematches: (bool) ($attributes['avoids_rematches'] ?? true),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'requires_opposed_allegiance' => $this->requiresOpposedAllegiance,
            'round_count' => $this->roundCount,
            'standings_visible' => $this->standingsVisible,
            'avoids_rematches' => $this->avoidsRematches,
        ];
    }

    /**
     * Return a copy with the given settings replaced.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function with(array $attributes): self
    {
        return self::fromArray([...$this->toArray(), ...$attributes]);
    }

    /**
     * These settings less any $format cannot hold: opposed Allegiances where
     * it cannot oppose them, a round count where it takes none. Whether
     * Rematches are avoided is kept whatever the format: only Random reads
     * it, so it holds nothing another format could break.
     */
    public function fitFor(PairingFormat $format): self
    {
        return new self(
            requiresOpposedAllegiance: $this->requiresOpposedAllegiance && $format->opposesAllegiances(),
            roundCount: $format->takesRoundCount() ? $this->roundCount : null,
            standingsVisible: $this->standingsVisible,
            avoidsRematches: $this->avoidsRematches,
        );
    }

    /**
     * @return array<string, null>
     */
    private static function defaults(): array
    {
        return [
            'requires_opposed_allegiance' => null,
            'round_count' => null,
            'standings_visible' => null,
            'avoids_rematches' => null,
        ];
    }

    /**
     * @param  array<int, mixed>  $arguments
     * @return CastsAttributes<self, self>
     */
    public static function castUsing(array $arguments): CastsAttributes
    {
        return new class implements CastsAttributes
        {
            /**
             * @param  array<string, mixed>  $attributes
             */
            public function get(mixed $model, string $key, mixed $value, array $attributes): EventSettings
            {
                if ($value === null) {
                    return new EventSettings();
                }

                /** @var array<string, mixed> $decoded */
                $decoded = json_decode((string) $value, true) ?? [];

                return EventSettings::fromArray($decoded);
            }

            /**
             * @param  array<string, mixed>  $attributes
             * @return array<string, string>
             */
            public function set(mixed $model, string $key, mixed $value, array $attributes): array
            {
                if (! $value instanceof EventSettings) {
                    throw new InvalidArgumentException(
                        'Event settings must be assigned as an '.EventSettings::class.' instance.'
                    );
                }

                return [$key => (string) json_encode($value->toArray())];
            }
        };
    }
}
