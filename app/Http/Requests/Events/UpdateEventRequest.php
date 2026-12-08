<?php

namespace App\Http\Requests\Events;

use App\Enums\Country;
use App\Enums\PairingFormat;
use App\Enums\RegistrationMode;
use App\Http\Requests\Events\Concerns\ValidatesEventColour;
use App\Models\Event;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Knuckles\Scribe\Attributes\BodyParam;

/**
 * The Event fields an Organiser may change, and only those.
 *
 * The refuse list is the decision here, not the accept list: slug is in every
 * Invite email already sent, and status moves the Event between states by
 * its own transitions. Game System and attendee_size are
 * refused conditionally — only once somebody has entered, because until then
 * nothing has been built at the old party size and no Faction has been chosen
 * against the old Game System. The timezone is refused once a Schedule block
 * exists, because every block's day is read in it. The pairing format is
 * refused once a Round has been paired, Draft included, because that Round
 * was paired under it; until then a change lets go of the settings the new
 * format cannot hold. Colour, registration_mode and, for a Random Event,
 * whether it avoids Rematches are accepted in any state: none strands
 * anything. See
 * docs/adr/0002-general-event-patch-endpoint.md before adding a field.
 */
#[BodyParam('name', 'string', 'What the Event is called.', required: false, example: 'London Grand Tournament')]
#[BodyParam('description', 'string', 'The blurb Players read on the Event screen.', required: false, example: 'A two-day Horus Heresy doubles event.')]
#[BodyParam('venue_name', 'string', 'The venue.', required: false, example: 'The Hall')]
#[BodyParam('venue_address', 'string', 'Street address of the venue.', required: false, example: '1 Example Street')]
#[BodyParam('venue_city', 'string', 'Town or city of the venue.', required: false, example: 'London')]
#[BodyParam('venue_country', 'string', 'Two-letter country code of the venue.', required: false, example: 'GB')]
#[BodyParam('starts_at', 'string', 'When the Event starts, as an ISO 8601 timestamp.', required: false, example: '2026-09-12T09:00:00+01:00')]
#[BodyParam('ends_at', 'string', 'When the Event ends, as an ISO 8601 timestamp.', required: false, example: '2026-09-13T18:00:00+01:00')]
#[BodyParam('registration_closes_at', 'string', 'When entry closes, as an ISO 8601 timestamp.', required: false, example: '2026-09-05T23:59:00+01:00')]
#[BodyParam('max_attendees', 'integer', 'How many parties may enter. Null for no limit, and never fewer than have already entered.', required: false, example: 32)]
#[BodyParam('colour', 'string', 'The Event Colour, as a lowercase #rrggbb hex. Null for the platform colour.', required: false, example: '#c2410c')]
#[BodyParam('registration_mode', 'string', 'Who may enter from now on: `open` for anyone, `invite_only` for those holding an Invite. Never removes anyone already entered.', required: false, enum: RegistrationMode::class, example: 'invite_only')]
#[BodyParam('pairing_format', 'string', 'How Rounds are paired: one of swiss, round_robin, knockout or random. Refused once a Round has been paired, Draft included. Settings the new format cannot hold are cleared: for a Knockout, opposed Allegiances and the round count.', required: false, example: 'round_robin')]
#[BodyParam('timezone', 'string', 'The IANA timezone the venue keeps. Refused once the Event has a Schedule block.', required: false, example: 'Europe/London')]
#[BodyParam('game_system_id', 'integer', 'The Game System the Event is played under. Refused once anybody has entered.', required: false, example: 4)]
#[BodyParam('attendee_size', 'integer', 'How many Players make up an Attendee: 1 for singles, up to 8. Refused once anybody has entered.', required: false, example: 2)]
#[BodyParam('settings', 'object', 'Only the settings that can change at any time. Any other key is refused.', required: false)]
#[BodyParam('settings.avoids_rematches', 'boolean', 'Whether a Random Event pairs without a Rematch while any pairing avoids one. Governs only Rounds paired from now on. Refused unless the Event is Random, or is being made Random in the same request.', required: false, example: false)]
class UpdateEventRequest extends FormRequest
{
    use ValidatesEventColour;

    public const PAIRING_FORMAT_FIXED = "Pairing format can't change once a round has been paired.";

    /**
     * An Event that is not publicly visible answers 404 to anyone but its
     * Organisers, exactly as reading it does: a 403 would confirm it exists.
     */
    protected function prepareForValidation(): void
    {
        $event = $this->event();

        abort_unless($event->isVisibleTo($this->user()), 404);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('organise', $this->event()) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'venue_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'venue_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'venue_city' => ['sometimes', 'nullable', 'string', 'max:255'],
            'venue_country' => ['sometimes', 'nullable', Rule::enum(Country::class)],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:'.$this->resolvedStart()],
            'registration_closes_at' => ['sometimes', 'nullable', 'date'],
            // An Event already fuller than the new cap is a validation failure
            // rather than an accepted over-fill: nobody is being turned out.
            'max_attendees' => ['sometimes', 'nullable', 'integer', 'min:'.max(1, $this->event()->attendees()->count())],
            // Presentation only, so editable whatever state the Event is in
            // (ADR 0002 amendment).
            'colour' => ['sometimes', ...$this->colourRules()],
            'registration_mode' => ['sometimes', 'required', Rule::enum(RegistrationMode::class)],

            // The shape an Event's entries are built at. Free while nobody
            // has entered; refused loudly the moment somebody has, because
            // changing either would strand the party sizes and the Factions
            // already chosen.
            'game_system_id' => $this->hasEntries()
                ? ['prohibited']
                : ['sometimes', 'integer', Rule::exists('game_systems', 'id')],
            'attendee_size' => $this->hasEntries()
                ? ['prohibited']
                : ['sometimes', 'integer', 'between:1,8'],

            // Every Schedule block is an absolute moment whose day is read
            // in this zone, so moving the zone under a schedule would move
            // blocks onto other days. Free until the first block exists.
            'timezone' => $this->event()->hasSchedule()
                ? ['prohibited']
                : ['sometimes', 'required', 'string', 'timezone:all'],

            // Every Round already paired, a Draft too, was paired under the
            // old format. Free until the first one exists.
            'pairing_format' => $this->event()->hasRounds()
                ? ['prohibited']
                : ['sometimes', 'required', Rule::enum(PairingFormat::class)->only(PairingFormat::available())],

            // Governs only Rounds paired from now on, so free at any time,
            // but only Random has the choice (ADR 0002 amendment).
            'settings' => ['sometimes', 'array:avoids_rematches'],
            'settings.avoids_rematches' => $this->resolvedPairingFormat() === PairingFormat::Random
                ? ['sometimes', 'boolean']
                // Not `prohibited`, which lets an empty value through.
                : ['missing'],

            // Refused loudly rather than quietly dropped, so a caller that
            // tries is told why instead of watching a change not happen.
            'slug' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'game_system_id.prohibited' => 'The game system cannot change once somebody has entered: their factions belong to the system they entered under.',
            ...$this->colourMessages(),
            'attendee_size.prohibited' => 'The team size cannot change once somebody has entered: every entry was built at the current size.',
            'pairing_format.prohibited' => self::PAIRING_FORMAT_FIXED,
            'pairing_format.Illuminate\\Validation\\Rules\\Enum' => 'Choose a pairing format that is available.',
            'settings.avoids_rematches.missing' => StoreEventRequest::AVOIDS_REMATCHES_RANDOM_ONLY,
            'timezone.prohibited' => 'The timezone cannot change once the event has a schedule: the schedule is written in it.',
        ];
    }

    /**
     * Whether anybody has entered yet — the line the two shape fields are
     * drawn at, regardless of the Event's status.
     */
    private function hasEntries(): bool
    {
        return $this->event()->attendees()->exists();
    }

    /**
     * The format this Event will have once the change lands, so a setting
     * sent beside a new format is judged by the format it is going to.
     */
    private function resolvedPairingFormat(): ?PairingFormat
    {
        $requested = $this->input('pairing_format');

        if ($this->has('pairing_format')) {
            return is_string($requested) ? PairingFormat::tryFrom($requested) : null;
        }

        return $this->event()->pairing_format;
    }

    /**
     * The validated changes to the Event's own columns.
     *
     * @return array<string, mixed>
     */
    public function eventAttributes(): array
    {
        return $this->safe()->except('settings');
    }

    /**
     * The settings sent, to be laid over the Event's stored settings rather
     * than replacing them. Empty when none were sent.
     *
     * @return array<string, mixed>
     */
    public function settingsChanges(): array
    {
        /** @var array<string, mixed> $settings */
        $settings = $this->validated('settings') ?? [];

        return $settings;
    }

    /**
     * The start this Event will have once the change lands, so a lone
     * `ends_at` is still checked against the day the Event actually begins.
     */
    private function resolvedStart(): string
    {
        $start = $this->has('starts_at')
            ? $this->input('starts_at')
            : $this->event()->starts_at;

        if ($start === null) {
            return Carbon::createFromTimestamp(0)->toIso8601String();
        }

        return Carbon::parse(is_string($start) ? $start : (string) $start)->toIso8601String();
    }

    /**
     * Empty when route model binding has not run, which only happens where the
     * docs generator instantiates this request outside a real request cycle.
     */
    public function event(): Event
    {
        $event = $this->route('event');

        return $event instanceof Event ? $event : new Event();
    }
}
