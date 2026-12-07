<?php

namespace App\Enums;

enum EventStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Active = 'active';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /**
     * Whether a Player who loses their place in the Event is told.
     *
     * Only while it is open or under way: once Completed or Cancelled,
     * everyone has already heard, or the Player never turned up.
     */
    public function announcesRemovals(): bool
    {
        return in_array($this, [self::Published, self::Active], true);
    }

    /**
     * Whether the public Events listing carries it. A Cancelled Event drops
     * out: nobody is looking for something to enter that was called off.
     */
    public function isListed(): bool
    {
        return match ($this) {
            self::Published, self::Active, self::Completed => true,
            self::Draft, self::Cancelled => false,
        };
    }

    /**
     * Whether anybody holding the link may open it. Only a Draft is its
     * Organisers' alone; a Cancelled Event stands as the record of what was
     * there, its notice saying it was called off.
     */
    public function isPubliclyVisible(): bool
    {
        return $this !== self::Draft;
    }

    /**
     * Whether its Rounds are everyone's: once it is under way, and after it
     * was cancelled, as the record of what was played.
     */
    public function hasRoundsVisible(): bool
    {
        return match ($this) {
            self::Active, self::Completed, self::Cancelled => true,
            self::Draft, self::Published => false,
        };
    }

    /**
     * Whether its Games take results and flags. Not Cancelled: that its Rounds
     * can be read does not mean they are still being played.
     */
    public function takesResults(): bool
    {
        return match ($this) {
            self::Active, self::Completed => true,
            self::Draft, self::Published, self::Cancelled => false,
        };
    }
}
