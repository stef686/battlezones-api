<?php

namespace App\Models;

use App\Enums\RoundStatus;
use Database\Factories\RoundFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $event_id
 * @property int $number
 * @property string|null $name
 * @property RoundStatus $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Event $event
 * @property-read Collection<int, Game> $games
 * @property-read int|null $games_count
 *
 * @method static \Database\Factories\RoundFactory factory($count = null, $state = [])
 * @method static Builder<static>|Round live()
 * @method static Builder<static>|Round newModelQuery()
 * @method static Builder<static>|Round newQuery()
 * @method static Builder<static>|Round query()
 * @method static Builder<static>|Round whereCreatedAt($value)
 * @method static Builder<static>|Round whereEventId($value)
 * @method static Builder<static>|Round whereId($value)
 * @method static Builder<static>|Round whereName($value)
 * @method static Builder<static>|Round whereNumber($value)
 * @method static Builder<static>|Round whereStatus($value)
 * @method static Builder<static>|Round whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Round extends Model
{
    /** @use HasFactory<RoundFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_id',
        'number',
        'name',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RoundStatus::class,
        ];
    }

    /**
     * Whether Players can see this Round's Games.
     *
     * Live is a latch: earlier Rounds stay Live as later ones are published.
     */
    public function isLive(): bool
    {
        return $this->status === RoundStatus::Live;
    }

    /**
     * Round $number of an Event, under its row lock, or null where there is
     * none.
     *
     * The id is read first and the row then locked by primary key. `rounds`
     * has no index on `(event_id, number)`, so a locking read on those two
     * would scan the Event's Rounds through `event_id` and lock every one it
     * passed, and two transactions locking Rounds in different orders could
     * then deadlock. Locked by key, only the one row is held.
     */
    public static function lockNumbered(int $eventId, int $number): ?self
    {
        $id = self::query()->where('event_id', $eventId)->where('number', $number)->value('id');

        return $id === null ? null : self::query()->whereKey($id)->lockForUpdate()->first();
    }

    public function isDraft(): bool
    {
        return $this->status === RoundStatus::Draft;
    }

    /**
     * Load everything RoundDetailResource reads, Games in table order.
     *
     * One list for every controller that answers with a Round's detail, so a
     * relation the resource starts reading is added once rather than missed
     * in one of them.
     */
    public function loadDetail(): static
    {
        return $this->load([
            'event.scoreTypes',
            'games' => fn (HasMany $query) => $query->orderBy('table_number'),
            'games.attendees.memberships.user',
            'games.attendees.memberships.faction',
            'games.scores.scoreType',
            'games.openResultFlag',
        ]);
    }

    /**
     * Whether any result has been recorded against this Round's Games.
     *
     * A result is any score on a contested Game, or a score somebody entered
     * on a Bye (any submitted Score Type, e.g. Victory Points). The Match
     * Points a Bye is awarded the moment it is paired are not one: nothing
     * has been played, and counting them would leave every Round with a Bye
     * stuck from generation onwards.
     *
     * Publishing can only be reversed while this is false: the alternative
     * once results exist is silently hiding scores Players have already seen.
     */
    public function hasResults(): bool
    {
        return GameScore::query()
            ->join('games', 'games.id', '=', 'game_scores.game_id')
            ->join('event_score_types', 'event_score_types.id', '=', 'game_scores.event_score_type_id')
            ->where('games.round_id', $this->getKey())
            ->where(fn (Builder $score) => $score
                ->where('games.is_bye', false)
                ->orWhere('event_score_types.is_derived', false))
            ->exists();
    }

    /**
     * The Games in this Round between Attendees who have already met.
     *
     * A rematch is not blocked — an Organiser swapping pairings has reasons of
     * their own — but the draft view has to say so, and stay truthful after
     * every swap, which is why this is derived rather than stored.
     *
     * @return array<int, true>
     */
    public function rematchGameIds(): array
    {
        $rows = DB::table('game_attendee as side')
            ->join('game_attendee as opponent', function ($join): void {
                $join->on('side.game_id', '=', 'opponent.game_id')
                    ->whereColumn('side.event_attendee_id', '<', 'opponent.event_attendee_id');
            })
            ->join('game_attendee as past_side', 'past_side.event_attendee_id', '=', 'side.event_attendee_id')
            ->join('game_attendee as past_opponent', function ($join): void {
                $join->on('past_opponent.game_id', '=', 'past_side.game_id')
                    ->whereColumn('past_opponent.event_attendee_id', '=', 'opponent.event_attendee_id');
            })
            ->join('games', 'games.id', '=', 'side.game_id')
            ->join('games as past_games', 'past_games.id', '=', 'past_side.game_id')
            ->join('rounds as past_rounds', 'past_rounds.id', '=', 'past_games.round_id')
            ->where('games.round_id', $this->getKey())
            ->where('past_games.id', '!=', DB::raw('games.id'))
            ->where('past_rounds.event_id', $this->event_id)
            ->distinct()
            ->pluck('side.game_id');

        return array_fill_keys($rows->map(fn ($id): int => (int) $id)->all(), true);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->where('status', RoundStatus::Live);
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return HasMany<Game, $this>
     */
    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }
}
