/**
 * Dates as a Player reads them on a phone: short, local, and without a year
 * unless the Event actually crosses one.
 *
 * Pass the Event's `timeZone` to read them on the hall's clock rather than
 * the phone's: an Event starting at 09:00 in Auckland starts the day before
 * in London, and a list of somebody's Events should name the day they are
 * held on.
 */
export function formatDateRange(start: string | null, end: string | null, timeZone?: string): string {
    if (start === null) {
        return '';
    }

    const from = new Date(start);
    const to = end === null ? null : new Date(end);

    if (Number.isNaN(from.getTime())) {
        return '';
    }

    const zone = timeZone === undefined ? {} : { timeZone };

    if (to === null || Number.isNaN(to.getTime()) || sameDay(from, to, zone)) {
        return full(from, zone);
    }

    return `${sameMonth(from, to, zone) ? day(from, zone) : short(from, zone)} – ${full(to, zone)}`;
}

type Zone = { timeZone?: string };

/** Year, month and day as they read on that clock, for comparing two dates. */
function calendar(date: Date, zone: Zone, fields: Intl.DateTimeFormatOptions): string {
    return date.toLocaleDateString('en-CA', { ...zone, ...fields });
}

function sameDay(a: Date, b: Date, zone: Zone): boolean {
    const fields = { year: 'numeric', month: '2-digit', day: '2-digit' } as const;

    return calendar(a, zone, fields) === calendar(b, zone, fields);
}

function sameMonth(a: Date, b: Date, zone: Zone): boolean {
    const fields = { year: 'numeric', month: '2-digit' } as const;

    return calendar(a, zone, fields) === calendar(b, zone, fields);
}

function day(date: Date, zone: Zone): string {
    return date.toLocaleDateString(undefined, { ...zone, day: 'numeric' });
}

function short(date: Date, zone: Zone): string {
    return date.toLocaleDateString(undefined, { ...zone, day: 'numeric', month: 'short' });
}

function full(date: Date, zone: Zone): string {
    return date.toLocaleDateString(undefined, { ...zone, weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
}

/**
 * The time as the hall reads it.
 *
 * Schedule times carry the Event's own UTC offset, so the wall clock is taken
 * straight out of the string rather than through a Date: converting it would
 * show a Player abroad the time lunch happens where they are standing, which
 * is never what a schedule means.
 */
export function wallClockTime(iso: string): string {
    return iso.slice(11, 16);
}

/**
 * A schedule day, short enough to be a tab: "26th Wed".
 *
 * From the plain `YYYY-MM-DD` the API groups by, parsed field by field rather
 * than through `new Date(...)`, which reads a bare date as UTC midnight and so
 * names the day before to anyone west of it.
 *
 * The date leads because a Player checking a schedule knows which day of the
 * Event they are standing in, not which weekday it happens to be, and two tabs
 * reading "Sat" and "Sun" are two tabs that look alike at a glance.
 */
export function shortDay(date: string): string {
    const [year, month, day] = date.split('-').map(Number);

    if (year === undefined || month === undefined || day === undefined) {
        return date;
    }

    const weekday = new Date(year, month - 1, day).toLocaleDateString(undefined, { weekday: 'short' });

    return `${day}${ordinal(day)} ${weekday}`;
}

/** English ordinal suffix: 1st, 2nd, 3rd, 4th, and the 11th–13th exceptions. */
function ordinal(day: number): string {
    if (day >= 11 && day <= 13) {
        return 'th';
    }

    return { 1: 'st', 2: 'nd', 3: 'rd' }[day % 10] ?? 'th';
}

/**
 * The UTC offset a zone is on for a given day, as "+01:00".
 *
 * Asked of the date rather than of now, because an Event that straddles a
 * clock change is one where "the offset" is two different things, and the one
 * that matters is the one the hall will be on when the block runs.
 */
export function offsetAt(date: string, timeZone: string): string {
    const [year, month, day] = date.split('-').map(Number);

    if (year === undefined || month === undefined || day === undefined) {
        return 'Z';
    }

    const parts = new Intl.DateTimeFormat('en-GB', { timeZone, timeZoneName: 'longOffset' })
        .formatToParts(Date.UTC(year, month - 1, day, 12));

    const named = parts.find((part) => part.type === 'timeZoneName')?.value ?? '';

    // "GMT" alone means no offset; "GMT+01:00" means one.
    return named === 'GMT' ? '+00:00' : named.replace('GMT', '');
}

/**
 * A date and a wall-clock time, as the timestamp the API stores.
 *
 * The time an Organiser types is the time the hall will read, so it is written
 * with the Event's offset rather than the phone's — a schedule typed on a
 * laptop in another country must not shift when it is read in the venue.
 */
export function eventTimestamp(date: string, time: string, timeZone: string): string {
    return `${date}T${time}:00${offsetAt(date, timeZone)}`;
}

/** The day a timestamp falls on in a given zone, as `YYYY-MM-DD`. */
export function dayInZone(iso: string, timeZone: string): string {
    return new Date(iso).toLocaleDateString('en-CA', { timeZone });
}

/** The wall clock a moment reads in a zone, as a datetime-local input holds it: `YYYY-MM-DDTHH:mm`. */
export function wallClockIn(iso: string, timeZone: string): string {
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date(iso));
    const part = (type: Intl.DateTimeFormatPartTypes): string => parts.find((candidate) => candidate.type === type)?.value ?? '';

    return `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}`;
}

/**
 * The moment that reads, in one zone, what another moment read in the zone
 * before it: 10:00 in London becomes 10:00 in New York. What moving an
 * Event's zone does to its own times, because the hall still opens when the
 * Organiser said it would.
 */
export function reanchored(iso: string, from: string, to: string): string {
    const [date = '', time = ''] = wallClockIn(iso, from).split('T');

    return eventTimestamp(date, time, to);
}

/**
 * A moment as the hall read it, day and time together: "Sat 12 Sep, 14:20".
 * For a moment that may be from another day of a multi-day Event, where the
 * time alone would read as today.
 */
export function dayAndTimeIn(iso: string, timeZone: string): string {
    return new Date(iso).toLocaleString(undefined, {
        timeZone,
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    });
}
