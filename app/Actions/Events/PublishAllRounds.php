<?php

namespace App\Actions\Events;

use App\Enums\PairingFormat;
use App\Enums\RoundStatus;
use App\Exceptions\CannotPublishRound;
use App\Jobs\NotifyRoundIsLive;
use App\Models\Event;
use App\Models\Round;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Publish every Round of a Round Robin at once, so Players see the whole
 * schedule in advance.
 *
 * The latest Round is published if it is a Draft, under the same checks as
 * publishing it alone, and every Round left in the schedule is paired and
 * published with it. Those Rounds skip the results gate, since a Round
 * Robin's pairings follow the schedule rather than the Standings. They skip
 * the Draft review too: Round 1's review covered the field they follow from.
 *
 * Only the current Round's Players are told now, and only if this made it
 * Live: Players already told their game is up are not told again. Each later Round tells its
 * Players when it becomes current, as its last Result lands
 * (`StoreGameResultController`).
 */
class PublishAllRounds
{
    public function __construct(private readonly GenerateRoundPairings $generateRoundPairings) {}

    /**
     * The Event's row is locked first and the Event read afresh from it, so
     * its format and settings hold until every Round commits; then the latest
     * Round's row, the lock publishing it alone and registration take.
     *
     * @return Collection<int, Round> every Round of the Event, in order
     *
     * @throws CannotPublishRound
     */
    public function execute(Event $event): Collection
    {
        $wasLive = DB::transaction(function () use ($event): array {
            $locked = Event::query()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            $event->setRawAttributes($locked->getAttributes(), sync: true);

            if ($event->pairing_format !== PairingFormat::RoundRobin) {
                throw CannotPublishRound::notARoundRobin();
            }

            $latest = Round::lockNumbered($event->getKey(), (int) $event->rounds()->max('number'))
                ?? throw CannotPublishRound::roundOneNotPaired();

            $wasLive = $event->rounds()->live()->pluck('id')->all();

            $published = false;

            if ($latest->isDraft()) {
                $event->ensureRoundCanBePublished($latest);
                $latest->update(['status' => RoundStatus::Live]);
                $published = true;
            }

            for ($number = $latest->number + 1; $number <= (int) $event->plannedRoundCount(); $number++) {
                $this->generateRoundPairings->pairAhead($event)->update(['status' => RoundStatus::Live]);
                $published = true;
            }

            if (! $published) {
                throw CannotPublishRound::everyRoundPublished();
            }

            return $wasLive;
        });

        $event->forgetCurrentRound();
        $current = $event->currentRound();

        if ($current instanceof Round && ! in_array($current->getKey(), $wasLive, true)) {
            NotifyRoundIsLive::dispatch($current, everyRoundPublished: true);
        }

        return $event->rounds()->orderBy('number')->get()->each->setRelation('event', $event);
    }
}
