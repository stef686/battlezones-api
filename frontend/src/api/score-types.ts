import type { ApiClient } from './client';

/**
 * A column an Event is scored on.
 *
 * `is_scored` says whether any Game has been scored under it — the flag the
 * format screen locks a row on, because removing a scored Score Type would
 * take its Game scores with it.
 */
export interface ScoreType {
    id: number;
    name: string;
    /** The heading it is shown under, where a column of numbers has no room for the name. */
    abbreviation: string;
    slug: string;
    sort_direction: 'asc' | 'desc';
    is_derived: boolean;
    is_primary: boolean;
    counts_for_ranking: boolean;
    ranking_order: number | null;
    win_points: string | null;
    draw_points: string | null;
    loss_points: string | null;
    display_order: number;
    is_scored: boolean;
}

/**
 * An Event's columns, and whether the ones Players enter are fixed yet.
 *
 * `submittedLocked` turns true once any Game has a Result: every Result
 * carries a value for each submitted column, so the API then refuses adding
 * or removing one, or switching a column between entered and worked out.
 */
export interface ScoreTypeSet {
    scoreTypes: ScoreType[];
    submittedLocked: boolean;
}

interface ScoreTypeSetBody {
    data: ScoreType[];
    meta?: { submitted_locked?: boolean };
}

/**
 * Unknown reads as locked, as the format screen treats a shape it cannot
 * confirm: the API is the backstop either way, but a control offered and then
 * refused is worse than one held back.
 */
function scoreTypeSetOf(body: ScoreTypeSetBody): ScoreTypeSet {
    return { scoreTypes: body.data, submittedLocked: body.meta?.submitted_locked !== false };
}

/** The columns this Event is scored on, in the order they are shown. Organisers only. */
export function fetchScoreTypes(client: ApiClient, slug: string): Promise<ScoreTypeSet> {
    return client.get<ScoreTypeSetBody>(`/api/events/${slug}/score-types`).then(scoreTypeSetOf);
}

/** One Score Type as an Organiser sends it back. Slugs are the server's alone. */
export interface ScoreTypeChange {
    /** Absent on a column being added: the Event does not have it yet. */
    id: number | null;
    name: string;
    /** Blank hands it back to the API, which works one out from the name. */
    abbreviation: string;
    sort_direction: 'asc' | 'desc';
    is_derived: boolean;
    is_primary: boolean;
    counts_for_ranking: boolean;
    win_points: number | null;
    draw_points: number | null;
    loss_points: number | null;
}

/**
 * Replace the whole ordered set in one request.
 *
 * Position sets the display order, and position among the rows counting for
 * ranking sets the ranking order, so the columns and the Standings can never
 * half-land against each other.
 */
export function replaceScoreTypes(client: ApiClient, slug: string, scoreTypes: ScoreTypeChange[]): Promise<ScoreTypeSet> {
    return client.put<ScoreTypeSetBody>(`/api/events/${slug}/score-types`, { score_types: scoreTypes })
        .then(scoreTypeSetOf);
}
