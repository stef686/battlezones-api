/**
 * The shapes the Event field components edit.
 *
 * Kept out of the components so a screen can build, compare and send these
 * without rendering anything: the settings and format screens read them from
 * the Event, and the create-event wizard starts them blank.
 *
 * Every value is the string its input holds. Turning `''` into null, a
 * datetime-local into an ISO moment and a points field into a number is the
 * sending screen's business, because only it knows the endpoint.
 */
import type { PairingFormat, RegistrationMode } from '@/api/events';
import type { ScoreType, ScoreTypeChange } from '@/api/score-types';

/** Edited by `EventDetailsFields`. Moments are `YYYY-MM-DDTHH:mm`, as a datetime-local input holds them. */
export interface EventDetails {
    name: string;
    starts_at: string;
    ends_at: string;
}

/** Edited by `EventVenueFields`. `venue_country` is an ISO code, blank for none. */
export interface EventVenue {
    venue_name: string;
    venue_address: string;
    venue_city: string;
    venue_country: string;
}

/** Edited by `EventShapeFields`. Numbers are text while being typed; blank places means no limit. */
export interface EventShape {
    game_system_id: string;
    attendee_size: string;
    max_attendees: string;
}

/**
 * Every pairing format, in the order they are offered. `available` mirrors
 * `PairingFormat::isAvailable()` on the API. Every format is built today; a
 * format added later and not built yet would be refused there, and is shown
 * here as coming soon rather than hidden, so an Organiser looking for it can
 * see it is on its way.
 */
export const PAIRING_FORMATS: readonly { value: PairingFormat; label: string; available: boolean }[] = [
    { value: 'swiss', label: 'Swiss', available: true },
    { value: 'round_robin', label: 'Round Robin', available: true },
    { value: 'knockout', label: 'Knockout', available: true },
    { value: 'random', label: 'Random', available: true },
];

/**
 * Whether Games in this format can be played between opposing sides. Mirrors
 * the API, which refuses a Round Robin that opposes Allegiances until #276,
 * and a Knockout for good: nothing could keep its later Games opposed.
 */
export function canOpposeAllegiances(format: PairingFormat): boolean {
    return format !== 'round_robin' && format !== 'knockout';
}

/**
 * Whether the format works out its own number of Rounds from the field, so
 * the Organiser is not asked for one. Mirrors the API, which refuses a
 * `round_count` for a Knockout.
 */
export function derivesRoundCount(format: PairingFormat): boolean {
    return format === 'knockout';
}

/**
 * What changing an Event to $format would clear, in the words the Format
 * screen warns with. Mirrors `EventSettings::fitFor()` on the API, which
 * clears whatever the new format cannot hold rather than refusing it.
 */
export function settingsClearedBy(
    event: { pairing_format: PairingFormat; requires_allegiance: boolean; round_count?: number | null },
    format: PairingFormat,
): string[] {
    if (format === event.pairing_format) {
        return [];
    }

    const cleared: string[] = [];
    const named = `a ${pairingFormatLabel(format).toLowerCase()}`;

    if (event.requires_allegiance && !canOpposeAllegiances(format)) {
        cleared.push(format === 'knockout'
            ? `Players will no longer pick a side: ${named} can't oppose allegiances.`
            : `Players will no longer pick a side: ${named} can't oppose allegiances yet.`);
    }

    const roundCount = event.round_count ?? null;

    if (roundCount !== null && derivesRoundCount(format)) {
        cleared.push(`The ${roundCount} rounds set will be cleared: ${named} runs as many rounds as its field needs.`);
    }

    return cleared;
}

/** Edited by `EventPlayFields`. Blank rounds means open-ended. */
export interface EventPlay {
    pairing_format: PairingFormat;
    round_count: string;
    requires_opposed_allegiance: boolean;
}

/** How a pairing format reads. */
export function pairingFormatLabel(format: PairingFormat): string {
    return PAIRING_FORMATS.find((candidate) => candidate.value === format)?.label ?? format;
}

/** Who may enter an Event, as Settings offers the choice. */
export const REGISTRATION_MODES: readonly { value: RegistrationMode; label: string; detail: string }[] = [
    { value: 'open', label: 'Open', detail: 'anyone can enter' },
    { value: 'invite_only', label: 'Invite only', detail: 'only people you invite can enter' },
];

/** How a Registration Mode reads. */
export function registrationModeLabel(mode: RegistrationMode): string {
    return REGISTRATION_MODES.find((candidate) => candidate.value === mode)?.label ?? mode;
}

/** How a team size reads: one Player is singles, anything more is a team of that size. */
export function teamSizeLabel(size: number): string {
    return size === 1 ? 'Singles — one player' : `Teams of ${size}`;
}

/** The messages a component shows, keyed by the field names of the shape it edits. */
export type FieldErrors = Record<string, string[]>;

/** A Score Type as `ScoreTypeListEditor` edits it: points are text while being typed. */
export interface ScoreTypeRow {
    /** Null on a column being added, which the API creates. */
    id: number | null;
    /** Stable for the life of the row, so a reorder does not remount its inputs. */
    key: string;
    name: string;
    /** Blank means the API works one out from the name. */
    abbreviation: string;
    sort_direction: 'asc' | 'desc';
    is_derived: boolean;
    is_primary: boolean;
    counts_for_ranking: boolean;
    win_points: string;
    draw_points: string;
    loss_points: string;
    is_scored: boolean;
}

export function scoreTypeRowOf(scoreType: ScoreType): ScoreTypeRow {
    return {
        id: scoreType.id,
        key: `saved-${scoreType.id}`,
        name: scoreType.name,
        abbreviation: scoreType.abbreviation,
        sort_direction: scoreType.sort_direction,
        is_derived: scoreType.is_derived,
        is_primary: scoreType.is_primary,
        counts_for_ranking: scoreType.counts_for_ranking,
        win_points: scoreType.win_points ?? '',
        draw_points: scoreType.draw_points ?? '',
        loss_points: scoreType.loss_points ?? '',
        is_scored: scoreType.is_scored,
    };
}

let added = 0;

/**
 * A blank column, ready to be named. Worked out from the result where asked:
 * once Results are in, that is the only kind of column that can be added.
 */
export function blankScoreTypeRow(derived = false): ScoreTypeRow {
    return {
        id: null,
        key: `new-${++added}`,
        name: '',
        abbreviation: '',
        sort_direction: 'desc',
        is_derived: derived,
        is_primary: false,
        counts_for_ranking: true,
        win_points: '',
        draw_points: '',
        loss_points: '',
        is_scored: false,
    };
}

function pointsOf(value: string): number | null {
    return value === '' ? null : Number(value);
}

/** A row as the API takes it back. Points only travel on a calculated column. */
export function scoreTypeChangeOf(row: ScoreTypeRow): ScoreTypeChange {
    return {
        id: row.id,
        name: row.name,
        abbreviation: row.abbreviation,
        sort_direction: row.sort_direction,
        is_derived: row.is_derived,
        is_primary: row.is_primary,
        counts_for_ranking: row.counts_for_ranking,
        win_points: row.is_derived ? pointsOf(row.win_points) : null,
        draw_points: row.is_derived ? pointsOf(row.draw_points) : null,
        loss_points: row.is_derived ? pointsOf(row.loss_points) : null,
    };
}

/**
 * Narrow a 422's messages to the ones under `prefix.`, keyed without it —
 * `score_types.0.name` becomes `0.name` — so an editor never learns which
 * endpoint's body it sits in.
 */
export function errorsUnder(errors: FieldErrors, prefix: string): FieldErrors {
    const lead = `${prefix}.`;

    return Object.fromEntries(Object.entries(errors)
        .filter(([field]) => field.startsWith(lead))
        .map(([field, messages]) => [field.slice(lead.length), messages]));
}
