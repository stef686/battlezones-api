<?php

namespace App\Enums;

enum PairingFormat: string
{
    case Swiss = 'swiss';
    case RoundRobin = 'round_robin';
    case Knockout = 'knockout';
    case Random = 'random';

    /**
     * Whether an Event may be created in this format: the guard that only a
     * built format is accepted (ADR 0006), rather than accepted and quietly
     * paired as something else.
     *
     * Every format is built today, so it accepts all four. It stays as the
     * seam a future format is added behind: the API sends it as `available`
     * and the create wizard renders an unavailable format as "Coming soon".
     */
    public function isAvailable(): bool
    {
        return match ($this) {
            self::Swiss, self::RoundRobin, self::Knockout, self::Random => true,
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
     * Whether each Round is paired from the Standings, so an Organiser
     * reviewing a Draft checks it by where each Attendee stands. Only Swiss:
     * the others pair by schedule, bracket or chance.
     */
    public function pairsFromStandings(): bool
    {
        return $this === self::Swiss;
    }

    /**
     * Whether Round 1 fixes the field for the rest of the Event: a Round
     * Robin's schedule and a Knockout's bracket are both derived from the
     * Attendees Round 1 places, so nobody can enter once it is Live.
     */
    public function fixesFieldAtRoundOne(): bool
    {
        return $this === self::RoundRobin || $this === self::Knockout;
    }

    /**
     * Whether Games in this format can be held between opposed Allegiances.
     * A Knockout never can, since nothing could keep its later Games opposed.
     */
    public function opposesAllegiances(): bool
    {
        return $this !== self::Knockout;
    }

    /**
     * Whether an Organiser sets how many Rounds this format runs. A Knockout
     * runs ⌈log₂ N⌉ Rounds of its field, so it takes no round count.
     */
    public function takesRoundCount(): bool
    {
        return $this !== self::Knockout;
    }

    /**
     * How the format reads in a sentence: "a round robin can't…".
     */
    public function inASentence(): string
    {
        return match ($this) {
            self::Swiss => 'a swiss event',
            self::RoundRobin => 'a round robin',
            self::Knockout => 'a knockout',
            self::Random => 'a random event',
        };
    }

    /**
     * @return list<self>
     */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $format): bool => $format->isAvailable()));
    }
}
