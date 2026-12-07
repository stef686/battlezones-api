<?php

namespace App\Enums;

enum PairingFormat: string
{
    case Swiss = 'swiss';
    case RoundRobin = 'round_robin';
    case Knockout = 'knockout';
    case Random = 'random';

    /**
     * Whether Rounds can be paired in this format yet.
     *
     * An Event may only be created in a format that is built (ADR 0006).
     * The rest are offered as coming soon rather than accepted and then
     * quietly paired as Swiss. Change this as each one lands (#168, #169).
     */
    public function isAvailable(): bool
    {
        return match ($this) {
            self::Swiss, self::RoundRobin => true,
            self::Knockout, self::Random => false,
        };
    }

    /**
     * Whether a Game between two Attendees who have already met is worth an
     * Organiser's notice. A Round Robin meets the same pairs again on purpose
     * once it plays past its schedule (#274), so there it says nothing.
     */
    public function flagsRematches(): bool
    {
        return $this !== self::RoundRobin;
    }

    /**
     * @return list<self>
     */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $format): bool => $format->isAvailable()));
    }
}
