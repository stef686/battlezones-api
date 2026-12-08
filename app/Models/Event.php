<?php

namespace App\Models;

use App\Casts\EventSettings;
use App\Enums\Allegiance;
use App\Enums\Country;
use App\Enums\EventOrganiserRole;
use App\Enums\EventStatus;
use App\Enums\PairingFormat;
use App\Enums\PollType;
use App\Enums\RegistrationMode;
use App\Exceptions\CancelledEventIsReadOnly;
use App\Exceptions\CannotPublishRound;
use App\Exceptions\EventFieldIsFixed;
use App\Exceptions\EventIsCancelled;
use App\Exceptions\EventIsDraft;
use App\Services\KnockoutBracket;
use App\Services\OpposedRoundRobinSchedule;
use App\Services\RoundRobinSchedule;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $game_system_id
 * @property int|null $club_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $banner_path
 * @property string|null $banner_small_path
 * @property string|null $colour
 * @property EventStatus $status
 * @property Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property PairingFormat $pairing_format
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property string|null $venue_name
 * @property string|null $venue_address
 * @property string|null $venue_city
 * @property Country|null $venue_country
 * @property int|null $max_attendees
 * @property int $attendee_size
 * @property RegistrationMode $registration_mode
 * @property Carbon|null $registration_closes_at
 * @property string $timezone
 * @property EventSettings|null $settings
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, EventAttendee> $attendees
 * @property-read int|null $attendees_count
 * @property-read Club|null $club
 * @property-read Collection<int, EventCustomField> $customFields
 * @property-read int|null $custom_fields_count
 * @property-read Collection<int, EventDocument> $documents
 * @property-read int|null $documents_count
 * @property-read GameSystem $gameSystem
 * @property-read Collection<int, EventInvite> $invites
 * @property-read int|null $invites_count
 * @property-read Collection<int, User> $organisers
 * @property-read int|null $organisers_count
 * @property-read Collection<int, Photo> $photos
 * @property-read int|null $photos_count
 * @property-read Collection<int, EventPoll> $polls
 * @property-read int|null $polls_count
 * @property-read Collection<int, Round> $rounds
 * @property-read int|null $rounds_count
 * @property-read Collection<int, EventScheduleBlock> $scheduleBlocks
 * @property-read int|null $schedule_blocks_count
 * @property-read Collection<int, EventScoreType> $scoreTypes
 * @property-read int|null $score_types_count
 * @property bool $standings_visible
 * @property-read Collection<int, EventUpdate> $updates
 * @property-read int|null $updates_count
 *
 * @method static \Database\Factories\EventFactory factory($count = null, $state = [])
 * @method static Builder<static>|Event listed()
 * @method static Builder<static>|Event newModelQuery()
 * @method static Builder<static>|Event newQuery()
 * @method static Builder<static>|Event query()
 * @method static Builder<static>|Event whereAttendeeSize($value)
 * @method static Builder<static>|Event whereBannerPath($value)
 * @method static Builder<static>|Event whereBannerSmallPath($value)
 * @method static Builder<static>|Event whereCancellationReason($value)
 * @method static Builder<static>|Event whereCancelledAt($value)
 * @method static Builder<static>|Event whereClubId($value)
 * @method static Builder<static>|Event whereColour($value)
 * @method static Builder<static>|Event whereCreatedAt($value)
 * @method static Builder<static>|Event whereDescription($value)
 * @method static Builder<static>|Event whereEndsAt($value)
 * @method static Builder<static>|Event whereGameSystemId($value)
 * @method static Builder<static>|Event whereId($value)
 * @method static Builder<static>|Event whereMaxAttendees($value)
 * @method static Builder<static>|Event whereName($value)
 * @method static Builder<static>|Event wherePairingFormat($value)
 * @method static Builder<static>|Event whereRegistrationClosesAt($value)
 * @method static Builder<static>|Event whereRegistrationMode($value)
 * @method static Builder<static>|Event whereSettings($value)
 * @method static Builder<static>|Event whereSlug($value)
 * @method static Builder<static>|Event whereStartsAt($value)
 * @method static Builder<static>|Event whereStatus($value)
 * @method static Builder<static>|Event whereTimezone($value)
 * @method static Builder<static>|Event whereUpdatedAt($value)
 * @method static Builder<static>|Event whereVenueAddress($value)
 * @method static Builder<static>|Event whereVenueCity($value)
 * @method static Builder<static>|Event whereVenueCountry($value)
 * @method static Builder<static>|Event whereVenueName($value)
 *
 * @mixin \Eloquent
 */
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    /**
     * What an Event Colour is stored as: a lowercase `#rrggbb` hex. One
     * spelling per colour, so two Events wearing the same one compare equal.
     */
    public const COLOUR_PATTERN = '/^#[0-9a-f]{6}$/';

    /**
     * @var array<string, EventPoll|null>
     */
    private array $openPolls = [];

    /**
     * @var array<string, EventPoll|null>
     */
    private array $latestPolls = [];

    /**
     * Memoised like the Polls above, and for the same reason: a schedule asks
     * every one of its Round blocks which Round is current, and that is one
     * question about the Event rather than one per block. Held per instance,
     * so a request that publishes a Round reads the answer on a fresh model.
     */
    private ?Round $currentRound = null;

    private bool $currentRoundLoaded = false;

    /**
     * Whether each User asked about organises this Event, keyed by their id.
     * A request asks it of several rules in turn (can the Event be seen, can
     * its Rounds, is this Round a Draft they may read), and the answer is one
     * fact about the request. Held per instance, like the memos above: adding
     * or removing an Organiser is read back on a fresh model.
     *
     * @var array<int, bool>
     */
    private array $organisedBy = [];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'game_system_id',
        'club_id',
        'name',
        'slug',
        'description',
        'banner_path',
        'banner_small_path',
        'colour',
        'status',
        'cancelled_at',
        'cancellation_reason',
        'pairing_format',
        'starts_at',
        'ends_at',
        'venue_name',
        'venue_address',
        'venue_city',
        'venue_country',
        'max_attendees',
        'attendee_size',
        'registration_mode',
        'registration_closes_at',
        'timezone',
        'settings',
        'standings_visible',
    ];

    /**
     * Settings are internal configuration read through the typed DTO, so they
     * are kept out of the model's array form; the toggle-able parts are
     * appended individually instead.
     *
     * @var list<string>
     */
    protected $hidden = ['settings'];

    /**
     * @var list<string>
     */
    protected $appends = ['standings_visible'];

    /**
     * Defaults that apply in memory as well as on insert.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'attendee_size' => 1,
        'registration_mode' => RegistrationMode::Open->value,
        'timezone' => 'UTC',
    ];

    /**
     * A change of pairing format lets go of the settings the new format
     * cannot hold, on every path that saves one — the Organiser's PATCH and
     * the admin panel alike — so no Event is left a Knockout with a round
     * count or a Round Robin opposing Allegiances (ADR 0002 amendment).
     */
    protected static function booted(): void
    {
        static::saving(function (Event $event): void {
            if ($event->isDirty('pairing_format')) {
                $event->settings = $event->settings->fitFor($event->pairing_format);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EventStatus::class,
            'cancelled_at' => 'datetime',
            'pairing_format' => PairingFormat::class,
            'venue_country' => Country::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'registration_closes_at' => 'datetime',
            'registration_mode' => RegistrationMode::class,
            'attendee_size' => 'integer',
            'settings' => EventSettings::class,
        ];
    }

    /**
     * Whether Standings are visible to Players.
     *
     * Backed by settings rather than a column of its own, but exposed as an
     * attribute so admin forms and seeders can read and write it by name.
     *
     * @return Attribute<bool, EventSettings>
     */
    protected function standingsVisible(): Attribute
    {
        return Attribute::make(
            get: fn (): bool => $this->settings->standingsVisible,
            set: fn (bool $visible): array => [
                'settings' => $this->settings->with(['standings_visible' => $visible]),
            ],
        );
    }

    /**
     * Whether entry to this Event has closed.
     *
     * A null deadline means registration stays open until an Organiser closes
     * it by hand, never that it is already closed.
     */
    public function registrationHasClosed(): bool
    {
        return $this->registration_closes_at !== null
            && $this->registration_closes_at->isPast();
    }

    /**
     * Whether every place has been taken.
     *
     * Counts parties, not people: an Event of 32 doubles teams has 64 Players
     * in the hall, and `max_attendees` is the number of parties it can pair.
     * A null limit is no limit, never a limit of nothing.
     *
     * Reads a loaded `attendees_count` when the caller has one, so a screen
     * that already counted does not count again.
     */
    public function isFull(): bool
    {
        if ($this->max_attendees === null) {
            return false;
        }

        return ($this->attendees_count ?? $this->attendees()->count()) >= $this->max_attendees;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeListed(Builder $query): void
    {
        $query->whereIn('status', array_map(
            fn (EventStatus $status): string => $status->value,
            array_filter(EventStatus::cases(), fn (EventStatus $status): bool => $status->isListed()),
        ));
    }

    /**
     * @return BelongsTo<GameSystem, $this>
     */
    public function gameSystem(): BelongsTo
    {
        return $this->belongsTo(GameSystem::class);
    }

    /**
     * @return BelongsTo<Club, $this>
     */
    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /**
     * @return HasMany<EventCustomField, $this>
     */
    public function customFields(): HasMany
    {
        return $this->hasMany(EventCustomField::class);
    }

    /**
     * @return HasMany<EventDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(EventDocument::class);
    }

    /**
     * @return HasMany<Photo, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class);
    }

    /**
     * @return HasMany<EventUpdate, $this>
     */
    public function updates(): HasMany
    {
        return $this->hasMany(EventUpdate::class);
    }

    /**
     * The Players trusted to run this Event.
     *
     * @return BelongsToMany<User, $this>
     */
    public function organisers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_organisers')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Whether this Player is competing at the Event, in any party.
     */
    public function isAttendedBy(User $user): bool
    {
        return EventAttendeeMembership::query()
            ->where('event_id', $this->getKey())
            ->where('user_id', $user->getKey())
            ->exists();
    }

    /**
     * Guests are accepted so that public read endpoints, which have no
     * authentication middleware to lean on, can ask this directly.
     */
    public function isOrganisedBy(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $this->organisedBy[$user->getKey()] ??= $this->organisers()->whereKey($user->getKey())->exists();
    }

    /**
     * A Draft exists only for its Organisers; to anyone else it should answer
     * 404, never 403, which would confirm it exists. A Cancelled Event is
     * readable by link, though no longer listed.
     * Deliberately not a policy ability: a public Event costs no query, a
     * guest is accepted, and Admins get no bypass.
     */
    public function isVisibleTo(?User $user): bool
    {
        return $this->status->isPubliclyVisible() || $this->isOrganisedBy($user);
    }

    /**
     * Rounds are everyone's once the Event is under way or was cancelled, and
     * its Organisers' always: nothing moves an Event to Active by itself, and an Organiser who
     * has generated pairings on a Published Event has to be able to read them.
     * Like isVisibleTo(), a guest is accepted, an Event under way costs no
     * query, and Admins get no bypass. Whether a Draft Round is shown is a
     * separate question, asked of the Round.
     */
    public function hasRoundsVisibleTo(?User $user): bool
    {
        return $this->status->hasRoundsVisible() || $this->isOrganisedBy($user);
    }

    /**
     * Nobody may enter, be added to, or be invited into an Event that is not
     * taking people in: a Draft, still being set up, or a Cancelled Event,
     * called off for good. Every way in calls this first.
     *
     * @throws EventIsDraft
     * @throws EventIsCancelled
     */
    public function ensureTakesEntries(): void
    {
        match ($this->status) {
            EventStatus::Draft => throw new EventIsDraft(),
            EventStatus::Cancelled => throw new EventIsCancelled(),
            default => null,
        };
    }

    /**
     * A Cancelled Event stands as the record of what was there, so nothing in
     * it may change, for anyone. Every Event-scoped API write is refused by
     * RefuseWritesToCancelledEvent; a write reached some other way (a token
     * link that names no Event in its route) calls this itself.
     *
     * @throws CancelledEventIsReadOnly
     */
    public function ensureIsNotCancelled(): void
    {
        if ($this->status === EventStatus::Cancelled) {
            throw new CancelledEventIsReadOnly();
        }
    }

    /**
     * Whether a Player allowed in could enter right now: the Event is
     * Published or Active, entry has not closed, a place is free and no
     * Round 1 has fixed the field. Who is allowed in — the Registration
     * Mode, an Organiser's say — is `EventPolicy::register`'s question.
     */
    public function isTakingEntries(): bool
    {
        return in_array($this->status, [EventStatus::Published, EventStatus::Active], true)
            && ! $this->registrationHasClosed()
            && ! $this->isFull()
            && ! $this->fieldIsFixed();
    }

    /**
     * Whether the field can no longer change: a Round Robin or a Knockout once
     * Round 1 is Live, because its schedule (ADR 0007) or bracket was derived
     * from the field that Round fixed. Organisers are no exception, unlike a
     * full Event.
     */
    public function fieldIsFixed(): bool
    {
        return $this->pairing_format->fixesFieldAtRoundOne()
            && $this->rounds()->live()->where('number', 1)->exists();
    }

    /**
     * Every way in calls this, beside `ensureTakesEntries()`, inside the
     * transaction that adds the Attendee.
     *
     * Round 1 is read under the same row lock publishing it takes, so the two
     * serialise: an entry that commits first is seen by publish, which then
     * refuses a Round 1 that leaves it out; a publish that commits first is
     * seen here.
     *
     * @throws EventFieldIsFixed
     */
    public function ensureFieldIsOpen(): void
    {
        if (! $this->pairing_format->fixesFieldAtRoundOne()) {
            return;
        }

        $roundOne = $this->rounds()->where('number', 1)->lockForUpdate()->first();

        if ($roundOne?->isLive() === true) {
            throw EventFieldIsFixed::forFormat($this->pairing_format);
        }
    }

    /**
     * Refuse to publish a Round that no longer fits the field it was paired
     * from. Called with the Round's row locked, the lock registration takes
     * on Round 1 too, so an entry either lands before this reads the field
     * and is seen, or waits and finds Round 1 Live.
     *
     * @throws CannotPublishRound
     */
    public function ensureRoundCanBePublished(Round $round): void
    {
        if ($round->number === 1
            && $this->pairing_format->fixesFieldAtRoundOne()
            && ! $this->roundOnePlacesTheField()) {
            throw CannotPublishRound::fieldChanged();
        }

        if (! $this->roundKeepsTheSides($round)) {
            throw CannotPublishRound::sidesChanged();
        }
    }

    /**
     * Whether Round 1's Games place exactly the field as it stands: every
     * Attendee not Dropped, nobody else. A Round Robin or a Knockout may only
     * publish Round 1 while this holds, or an entry made since it was paired
     * would be left out of the whole schedule (ADR 0007) or bracket.
     */
    public function roundOnePlacesTheField(): bool
    {
        $placed = $this->roundOneAttendeeIds()->pluck('game_attendee.event_attendee_id');
        $field = $this->attendees()->whereNull('dropped_at')->pluck('id');

        return $placed->diff($field)->isEmpty() && $field->diff($placed)->isEmpty();
    }

    /**
     * Everyone Round 1 placed, Byes included, in id order: the field a Round
     * Robin's whole schedule is derived from, whoever has entered or dropped
     * since. Read under a shared lock, so inside a transaction an Attendee
     * cannot be deleted from under whatever is built from it.
     *
     * @return Collection<int, EventAttendee>
     */
    public function roundOneField(): Collection
    {
        return $this->attendees()
            ->whereIn('id', $this->roundOneAttendeeIds())
            ->orderBy('id')
            ->sharedLock()
            ->get();
    }

    /**
     * The ids of the Attendees Round 1's Games place, Byes included: the field
     * a Round Robin's schedule is derived from.
     */
    public function roundOneAttendeeIds(): QueryBuilder
    {
        return DB::table('game_attendee')
            ->join('games', 'games.id', '=', 'game_attendee.game_id')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $this->getKey())
            ->where('rounds.number', 1)
            ->select('game_attendee.event_attendee_id');
    }

    public function isLedBy(User $user): bool
    {
        return $this->organisers()
            ->whereKey($user->getKey())
            ->wherePivot('role', EventOrganiserRole::Lead->value)
            ->exists();
    }

    /**
     * @return HasMany<EventAttendee, $this>
     */
    public function attendees(): HasMany
    {
        return $this->hasMany(EventAttendee::class);
    }

    /**
     * @return HasMany<EventInvite, $this>
     */
    public function invites(): HasMany
    {
        return $this->hasMany(EventInvite::class);
    }

    /**
     * Whether play has started as far as the Players are concerned.
     *
     * Anything a pairing depends on freezes here: changing it afterwards would
     * retroactively invalidate Games that have already been published.
     */
    public function hasLiveRound(): bool
    {
        return $this->rounds()->live()->exists();
    }

    /**
     * Whether any Game in the Event has a Result.
     *
     * A Result is what `Game::hasResult()` says it is, a submission. A Bye's
     * auto-awarded Match Points are not one (#231); a Bye whose scores an
     * Organiser has entered is. Once one exists, the submitted Score Types are
     * fixed, because every Result carries a value for each of them.
     */
    public function hasResults(): bool
    {
        return Game::query()
            ->whereIn('round_id', $this->rounds()->select('id'))
            ->whereNotNull('submitted_at')
            ->exists();
    }

    /**
     * The Round the field is playing, derived rather than stored: the
     * earliest Live Round still waiting on results, or the last Live Round
     * once every Live Round is done. Ordinarily only the latest Live Round
     * can be unfinished, so that is the one; a Round Robin may publish every
     * Round at once, and then the field is on the first it has not finished.
     * A Bye waits on nobody. A pointer on the Event could only disagree.
     *
     * One query, because the pulse polls it: Rounds still waiting first, the
     * earliest of them, then the rest, the latest of them. Memoised per
     * instance; `forgetCurrentRound()` reads it afresh after a write.
     */
    public function currentRound(): ?Round
    {
        if (! $this->currentRoundLoaded) {
            $this->currentRound = $this->rounds()->live()
                ->withExists(['games as is_waiting' => fn (Builder $games) => $games
                    ->where('is_bye', false)
                    ->whereNull('submitted_at')])
                ->orderByDesc('is_waiting')
                ->orderByRaw('case when is_waiting then number else -number end')
                ->first();
            $this->currentRoundLoaded = true;
        }

        return $this->currentRound;
    }

    /** Drop the memoised current Round, so the next ask reads it afresh. */
    public function forgetCurrentRound(): void
    {
        $this->currentRoundLoaded = false;
        $this->currentRound = null;
    }

    /**
     * @return HasMany<Round, $this>
     */
    public function rounds(): HasMany
    {
        return $this->hasMany(Round::class);
    }

    /**
     * How many Rounds the Event will run, where that is known.
     *
     * Every format runs to its round count where it has one: a Round Robin
     * stops part way through its schedule, or starts it again past its end
     * (#274). Without one, Swiss and Random are open-ended and a Round Robin plays its
     * schedule once, which is only known once Round 1 has fixed the field
     * (ADR 0007). A Knockout never has one: it runs ⌈log₂ N⌉ Rounds of the
     * field Round 1 placed, or of the entries so far before Round 1 exists.
     */
    public function plannedRoundCount(): ?int
    {
        $roundCount = $this->settings->roundCount;

        if ($this->pairing_format === PairingFormat::Knockout) {
            return $this->knockoutRoundCount();
        }

        if ($roundCount !== null || $this->pairing_format !== PairingFormat::RoundRobin) {
            return $roundCount;
        }

        if ($this->settings->requiresOpposedAllegiance) {
            return $this->opposedRoundRobinLength();
        }

        $fieldSize = $this->roundOneAttendeeIds()->count();

        return $fieldSize === 0 ? null : RoundRobinSchedule::lengthFor($fieldSize);
    }

    /**
     * The schedule a Round Robin's field yields: everyone against everyone,
     * or, where the Event opposes Allegiances, every Loyalist against every
     * Traitor and never their own side, the larger side taking the Byes.
     *
     * @param  Collection<int, EventAttendee>  $field  in id order
     * @return RoundRobinSchedule<EventAttendee>|OpposedRoundRobinSchedule<EventAttendee>
     */
    public function roundRobinSchedule(Collection $field): RoundRobinSchedule|OpposedRoundRobinSchedule
    {
        if (! $this->settings->requiresOpposedAllegiance) {
            return new RoundRobinSchedule($field->values()->all());
        }

        return new OpposedRoundRobinSchedule(
            $field->where('allegiance', Allegiance::Loyalist)->values()->all(),
            $field->where('allegiance', Allegiance::Traitor)->values()->all(),
        );
    }

    /**
     * Whether $round still keeps the sides apart as they stand now. Allegiance
     * can change while a Round is a Draft, so a Game paired across the sides
     * may since sit one side against itself. And an opposed Round Robin's
     * whole schedule is read from its Round 1 field's sides, so Round 1 must
     * still be the Round those sides give, or later Rounds would follow a
     * schedule Round 1 never played. Always true where nothing is opposed.
     */
    public function roundKeepsTheSides(Round $round): bool
    {
        if (! $this->settings->requiresOpposedAllegiance) {
            return true;
        }

        $games = $round->games()->with('attendees')->get();

        $opposed = $games->where('is_bye', false)->every(
            fn (Game $game): bool => $game->attendees->pluck('allegiance')->filter()->unique()->count() === 2,
        );

        if (! $opposed) {
            return false;
        }

        if ($round->number !== 1 || $this->pairing_format !== PairingFormat::RoundRobin) {
            return true;
        }

        $field = $games->flatMap(fn (Game $game) => $game->attendees)->sortBy('id')->values();
        $scheduled = $this->roundRobinSchedule(new Collection($field->all()))->round(1);

        $idsOf = fn (iterable $attendees): array => collect($attendees)->pluck('id')->sort()->values()->all();
        $pairsOf = fn (iterable $pairs): array => collect($pairs)->map($idsOf)->sortBy(fn (array $pair): int => $pair[0])->values()->all();

        return $pairsOf($scheduled['pairs']) === $pairsOf($games->where('is_bye', false)->map(fn (Game $game) => $game->attendees))
            && $idsOf($scheduled['byes']) === $idsOf($games->where('is_bye', true)->flatMap(fn (Game $game) => $game->attendees));
    }

    /**
     * The larger side of the Round 1 field, which is how many Rounds every
     * Loyalist takes to meet every Traitor; null before Round 1 exists.
     */
    private function opposedRoundRobinLength(): ?int
    {
        $sides = $this->attendees()
            ->whereIn('id', $this->roundOneAttendeeIds())
            ->toBase()
            ->selectRaw('allegiance, count(*) as size')
            ->groupBy('allegiance')
            ->pluck('size', 'allegiance');

        $length = OpposedRoundRobinSchedule::lengthFor(
            (int) ($sides[Allegiance::Loyalist->value] ?? 0),
            (int) ($sides[Allegiance::Traitor->value] ?? 0),
        );

        return $length === 0 ? null : $length;
    }

    private function knockoutRoundCount(): ?int
    {
        $fieldSize = $this->rounds()->where('number', 1)->exists()
            ? $this->roundOneAttendeeIds()->count()
            : $this->attendees()->whereNull('dropped_at')->count();

        return $fieldSize < 2 ? null : KnockoutBracket::roundCountFor($fieldSize);
    }

    /**
     * Whether this Attendee has a result in every Round of a complete Event.
     *
     * Derived, never stored: a per-Attendee flag would need a writer on every
     * path that can complete a team's last Game — submission, Organiser
     * correction, bye scoring — and the one that gets missed silently locks a
     * team out of voting.
     *
     * The planned Round count is what makes the denominator definite. Without
     * it a team that finished Round 3 looks complete while Round 4 has yet to
     * be generated. A Round Robin plans its schedule's length, so one left
     * without a round count still completes. A Knockout Attendee is done once
     * knocked out, or once they have won the final.
     */
    public function hasCompletedEveryRound(EventAttendee $attendee): bool
    {
        if ($this->pairing_format === PairingFormat::Knockout) {
            return $this->hasFinishedKnockout($attendee);
        }

        $roundCount = $this->plannedRoundCount();

        if ($roundCount === null) {
            return false;
        }

        $rounds = $this->rounds()->count();

        if ($rounds !== $roundCount) {
            return false;
        }

        $scoredRounds = GameScore::query()
            ->where('event_attendee_id', $attendee->getKey())
            ->join('games', 'games.id', '=', 'game_scores.game_id')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $this->getKey())
            ->distinct()
            ->count('rounds.id');

        return $scoredRounds === $roundCount;
    }

    /**
     * Whether this Attendee's Knockout is over: their latest Game has a
     * winner, and it is either somebody else or it was the final. A level
     * Game is not over until someone is named to go through.
     */
    private function hasFinishedKnockout(EventAttendee $attendee): bool
    {
        $latest = Game::query()
            ->select('games.*')
            ->join('rounds', 'rounds.id', '=', 'games.round_id')
            ->where('rounds.event_id', $this->getKey())
            ->whereHas('attendees', fn (Builder $query) => $query->whereKey($attendee->getKey()))
            ->orderByDesc('rounds.number')
            ->with(['round', 'attendees', 'scores'])
            ->first();

        // Scored for both sides, as the other formats count a Round complete.
        if (! $latest instanceof Game
            || (! $latest->is_bye && $latest->scores->pluck('event_attendee_id')->unique()->count() < 2)) {
            return false;
        }

        $winnerId = $latest->goesThroughId($this->scoreTypes()->get());

        if ($winnerId === null) {
            return false;
        }

        return $winnerId !== $attendee->getKey() || $latest->round->number === $this->plannedRoundCount();
    }

    /**
     * The Poll of this type that is taking votes right now, if any.
     *
     * Memoised per instance: a schedule of twenty blocks would otherwise ask
     * the same question of the same Event once per painting block on the page.
     */
    public function openPoll(PollType $type): ?EventPoll
    {
        if (! array_key_exists($type->value, $this->openPolls)) {
            $this->openPolls[$type->value] = $this->polls()
                ->open()
                ->where('type', $type->value)
                ->orderByDesc('id')
                ->first();
        }

        return $this->openPolls[$type->value];
    }

    /**
     * The most recent Poll of this type, open or not.
     */
    public function latestPoll(PollType $type): ?EventPoll
    {
        if (! array_key_exists($type->value, $this->latestPolls)) {
            $this->latestPolls[$type->value] = $this->polls()
                ->where('type', $type->value)
                ->orderByDesc('id')
                ->first();
        }

        return $this->latestPolls[$type->value];
    }

    /**
     * @return HasMany<EventPoll, $this>
     */
    public function polls(): HasMany
    {
        return $this->hasMany(EventPoll::class);
    }

    /**
     * Whether any Round has been paired, Draft included: the first thing
     * built against the pairing format, which fixes it (ADR 0002 amendment).
     */
    public function hasRounds(): bool
    {
        return $this->rounds()->exists();
    }

    /**
     * Whether any Schedule block has been written in the Event's timezone,
     * which is what fixes the timezone (ADR 0002 amendment).
     */
    public function hasSchedule(): bool
    {
        return $this->scheduleBlocks()->exists();
    }

    /**
     * @return HasMany<EventScheduleBlock, $this>
     */
    public function scheduleBlocks(): HasMany
    {
        return $this->hasMany(EventScheduleBlock::class);
    }

    /**
     * @return HasMany<EventScoreType, $this>
     */
    public function scoreTypes(): HasMany
    {
        return $this->hasMany(EventScoreType::class);
    }

    /**
     * The one Score Type a listing of Games leads with.
     *
     * An Event can be scored on any number of columns, and a Game listing has
     * room for one number per team. The Organiser marks which one that is;
     * where nobody has, the first column played for at the table wins, since a
     * derived column (Match Points from the result) says less at a glance than
     * the score the result was worked out from.
     *
     * A caller that has already put the Score Types in display order passes
     * them in rather than paying for the sort twice.
     *
     * @param  Collection<int, EventScoreType>|null  $ordered
     */
    public function primaryScoreType(?Collection $ordered = null): ?EventScoreType
    {
        $ordered ??= $this->scoreTypes->sortBy('display_order')->values();

        return $ordered->firstWhere('is_primary', true)
            ?? $ordered->firstWhere('is_derived', false)
            ?? $ordered->first();
    }
}
