import { VueQueryPlugin } from '@tanstack/vue-query';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Router } from 'vue-router';

import { createApiClient } from '@/api';
import { InMemoryTokenStorage } from '@/api/token-storage';
import { shortDay, wallClockTime } from '@/lib/dates';
import { createAppRouter } from '@/router';
import AttendeesView from '@/views/AttendeesView.vue';
import AttendeeView from '@/views/AttendeeView.vue';
import EventView from '@/views/EventView.vue';
import ScheduleView from '@/views/ScheduleView.vue';

const EVENT_SLUG = 'london-grand-tournament';

function eventBody(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            id: 1,
            name: 'London Grand Tournament',
            slug: EVENT_SLUG,
            description: 'A two-day Horus Heresy doubles event.',
            status: 'published',
            starts_at: '2026-09-12T09:00:00Z',
            ends_at: '2026-09-13T18:00:00Z',
            max_attendees: 32,
            attendee_size: 2,
            requires_allegiance: true,
            registration_mode: 'open',
            registration_closes_at: null,
            attendees_count: 18,
            is_full: false,
            game_system: { id: 1, name: 'The Horus Heresy', slug: 'horus-heresy' },
            venue: { name: 'The Hall', address: '1 Example Street', city: 'London', country: 'GB' },
            documents: [{ id: 5, name: 'Player pack', url: 'https://example.test/pack.pdf', created_at: null }],
            viewer: null,
            ...overrides,
        },
    };
}

const SCHEDULE = {
    data: [
        {
            date: '2026-09-12',
            blocks: [
                {
                    id: 1,
                    label: 'Registration',
                    type: 'other',
                    starts_at: '2026-09-12T08:30:00+01:00',
                    ends_at: '2026-09-12T09:15:00+01:00',
                    display_order: 0,
                    target_id: null,
                    target_state: null,
                    round: null,
                },
                {
                    id: 2,
                    label: 'Round 1',
                    type: 'round',
                    starts_at: '2026-09-12T09:30:00+01:00',
                    ends_at: '2026-09-12T12:00:00+01:00',
                    display_order: 1,
                    target_id: 4,
                    target_state: 'live',
                    round: { id: 4, number: 1, name: 'Round 1', status: 'live' },
                },
            ],
        },
    ],
};

const ATTENDEES = {
    data: [
        {
            id: 9,
            name: 'Sons of Terra',
            allegiance: 'loyalist',
            avatar: 'https://uploads.test/badge.webp',
            members: [{ id: 12, name: 'Ada Lovelace', faction: { id: 3, name: 'Imperial Fists' } }],
        },
        {
            id: 10,
            name: 'The Warmaster\'s Own',
            allegiance: 'traitor',
            members: [{ id: 13, name: 'Tarik Torgaddon', faction: null }],
        },
    ],
    meta: { current_page: 1, last_page: 2, total: 24 },
};

const ATTENDEE = {
    data: {
        id: 9,
        name: 'Sons of Terra',
        allegiance: 'loyalist',
        members: [
            { id: 12, name: 'Ada Lovelace', faction: { id: 3, name: 'Imperial Fists' } },
            { id: 13, name: 'Grace Hopper', faction: null },
        ],
        checked_in_at: null,
    },
};

const NOT_FOUND = { status: 404, body: { message: 'Not Found.' } };

function stubApi(routes: Record<string, { status: number; body?: unknown }>) {
    const fetch = vi.fn((url: string, init?: RequestInit) => {
        void init;

        const path = String(url).replace('https://api.test', '').split('?')[0] ?? '';
        const match = Object.entries(routes).find(([pattern]) => path.endsWith(pattern));
        const { status, body } = match?.[1] ?? NOT_FOUND;

        return Promise.resolve({
            ok: status >= 200 && status < 300,
            status,
            headers: new Headers(),
            json: () => Promise.resolve(body ?? null),
        });
    });

    vi.stubGlobal('fetch', fetch);

    return fetch;
}

let router: Router;
let pinia: ReturnType<typeof createPinia>;

function mountView(component: unknown, props: Record<string, unknown> = { eventSlug: EVENT_SLUG }) {
    return mount(component as never, ({
        props,
        global: {
            plugins: [
                pinia,
                router,
                [VueQueryPlugin, { queryClientConfig: { defaultOptions: { queries: { retry: false } } } }],
            ],
        },
    }) as never);
}

beforeEach(async () => {
    window.localStorage.clear();
    pinia = createPinia();
    setActivePinia(pinia);

    router = createAppRouter();
    createApiClient(router, { baseUrl: 'https://api.test', storage: new InMemoryTokenStorage() });

    await router.push(`/events/${EVENT_SLUG}`);
    await router.isReady();
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('the event page', () => {
    it('shows the details, the venue and the documents', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() } });

        const view = mountView(EventView);
        await flushPromises();

        expect(view.get('[data-testid="event-description"]').text()).toContain('doubles event');
        expect(view.get('[data-testid="event-places"]').text()).toBe('18 of 32 places taken');

        // The name, the game system and the dates belong to the event header,
        // which draws them above every screen of the event.
        expect(view.find('[data-testid="event-name"]').exists()).toBe(false);
        expect(view.find('[data-testid="event-dates"]').exists()).toBe(false);

        expect(view.findAll('[data-testid="venue-line"]').map((line) => line.text()))
            .toEqual(['The Hall', '1 Example Street', 'London', 'GB']);

        const document = view.get('[data-testid="document-5"]');
        expect(document.attributes('href')).toBe('https://example.test/pack.pdf');
        // Opened in a new tab, and never handed the opener.
        expect(document.attributes('rel')).toContain('noopener');
    });

    it('treats an event nobody may see exactly as one that does not exist', async () => {
        stubApi({});

        const view = mountView(EventView);
        await flushPromises();

        const notice = view.get('[data-testid="missing"]').text().toLowerCase();

        expect(notice).toContain('not found');
        expect(notice).not.toContain('private');
        expect(notice).not.toContain('hidden');
        expect(notice).not.toContain('permission');
        expect(notice).not.toContain('published');
    });

    it('leaves running the event to the nav, even for an organiser', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: eventBody({
                    viewer: {
                        is_organiser: true,
                        is_lead_organiser: true,
                        is_attendee: false,
                        attendee_id: null,
                        permissions: { organise: true, register: true, manage_organisers: true },
                    },
                }),
            },
        });

        const organiser = mountView(EventView);
        await flushPromises();

        expect(organiser.find('[data-testid="organiser-controls"]').exists()).toBe(false);
        expect(organiser.find('[data-testid="organise-link"]').exists()).toBe(false);
    });

    it('leaves my team to the nav, and offers entry only to a reader who may enter', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: eventBody({
                    viewer: {
                        is_organiser: false,
                        is_lead_organiser: false,
                        is_attendee: true,
                        attendee_id: 9,
                        // An organiser who has entered keeps the permission,
                        // since they may still register other parties.
                        permissions: { organise: false, register: true, manage_organisers: false },
                    },
                }),
            },
        });

        const view = mountView(EventView);
        await flushPromises();

        expect(view.find('[data-testid="my-team-link"]').exists()).toBe(false);
        expect(view.find('[data-testid="register-link"]').exists()).toBe(false);

        stubApi({
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: eventBody({
                    viewer: {
                        is_organiser: false,
                        is_lead_organiser: false,
                        is_attendee: false,
                        attendee_id: null,
                        permissions: { organise: false, register: true, manage_organisers: false },
                    },
                }),
            },
        });

        pinia = createPinia();
        setActivePinia(pinia);
        const outsider = mountView(EventView);
        await flushPromises();

        expect(outsider.find('[data-testid="register-link"]').exists()).toBe(true);
    });
});

describe('entry by invitation', () => {
    function readerWho(mayRegister: boolean) {
        return {
            is_organiser: false,
            is_lead_organiser: false,
            is_attendee: false,
            attendee_id: null,
            permissions: { organise: false, register: mayRegister, manage_organisers: false },
        };
    }

    async function eventScreen(overrides: Record<string, unknown>) {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: eventBody({ is_taking_entries: true, ...overrides }),
            },
        });

        const view = mountView(EventView);
        await flushPromises();

        return view;
    }

    it('tells a guest that entry is by invitation only', async () => {
        const view = await eventScreen({ registration_mode: 'invite_only', viewer: null });

        expect(view.get('[data-testid="invitation-only"]').text()).toContain('Entry is by invitation only.');
        expect(view.find('[data-testid="register-link"]').exists()).toBe(false);

        // A guest may hold an Invite: signing in is how they would use it.
        expect(view.get('[data-testid="invitation-sign-in"]').attributes('href'))
            .toBe(`/login?redirect=/events/${EVENT_SLUG}`);
    });

    it('tells a player who was not invited, in place of the enter button', async () => {
        const view = await eventScreen({ registration_mode: 'invite_only', viewer: readerWho(false) });

        expect(view.get('[data-testid="invitation-only"]').text()).toBe('Entry is by invitation only.');
        expect(view.find('[data-testid="invitation-sign-in"]').exists()).toBe(false);
        expect(view.find('[data-testid="register-link"]').exists()).toBe(false);
    });

    it('offers an invited player the enter button', async () => {
        const view = await eventScreen({ registration_mode: 'invite_only', viewer: readerWho(true) });

        expect(view.find('[data-testid="register-link"]').exists()).toBe(true);
        expect(view.find('[data-testid="invitation-only"]').exists()).toBe(false);
    });

    it('says nothing of invitations to someone already entered', async () => {
        const view = await eventScreen({
            registration_mode: 'invite_only',
            viewer: { ...readerWho(false), is_attendee: true, attendee_id: 9 },
        });

        expect(view.find('[data-testid="invitation-only"]').exists()).toBe(false);
    });

    it('says nothing of invitations where the event is not taking entries, as when it is over', async () => {
        const view = await eventScreen({
            registration_mode: 'invite_only',
            status: 'completed',
            is_taking_entries: false,
            viewer: null,
        });

        expect(view.find('[data-testid="invitation-only"]').exists()).toBe(false);
    });

    it('says nothing of invitations on an open event', async () => {
        const view = await eventScreen({ viewer: readerWho(false) });

        expect(view.find('[data-testid="invitation-only"]').exists()).toBe(false);
    });
});

describe('the schedule', () => {
    it('reads the time the hall reads, not the one the reader is standing in', () => {
        // 09:30 at the Event, whatever timezone the phone is set to.
        expect(wallClockTime('2026-09-12T09:30:00+01:00')).toBe('09:30');
        expect(wallClockTime('2026-09-12T09:30:00-05:00')).toBe('09:30');
    });

    it('names the day the API grouped by, not the day before it', () => {
        // A bare date read as UTC midnight shows the day before to anyone west
        // of Greenwich, which is the whole hazard here.
        expect(shortDay('2026-09-12')).toBe('12th Sat');

        // The ordinal is not a suffix table anyone gets right by accident.
        expect(shortDay('2026-09-01')).toContain('1st');
        expect(shortDay('2026-09-11')).toContain('11th');
        expect(shortDay('2026-09-22')).toContain('22nd');
        expect(shortDay('2026-09-23')).toContain('23rd');
    });

    it('renders each day in order, marking what is live', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SCHEDULE } });

        const view = mountView(ScheduleView);
        await flushPromises();

        const times = view.findAll('[data-testid="block-time"]').map((node) => node.text());
        expect(times).toEqual(['08:30', '09:30']);

        expect(view.get('[data-testid="block-2"]').find('[data-testid="block-live"]').exists()).toBe(true);
        expect(view.get('[data-testid="block-1"]').find('[data-testid="block-live"]').exists()).toBe(false);
    });

    it('badges a round the event has moved past as finished rather than as now', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/schedule`]: {
                status: 200,
                body: {
                    data: [{
                        date: '2026-09-12',
                        blocks: [
                            { ...SCHEDULE.data[0]!.blocks[1]!, id: 5, label: 'Round 1', target_state: 'finished' },
                            { ...SCHEDULE.data[0]!.blocks[1]!, id: 6, label: 'Round 2', target_state: 'live' },
                        ],
                    }],
                },
            },
        });

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.get('[data-testid="block-5"]').find('[data-testid="block-finished"]').exists()).toBe(true);
        expect(view.get('[data-testid="block-6"]').find('[data-testid="block-live"]').exists()).toBe(true);
    });

    it('tabs the days, and opens on the one being played', async () => {
        const SECOND_DAY = {
            data: [
                {
                    date: '2026-09-12',
                    blocks: [{ ...SCHEDULE.data[0]!.blocks[0]!, target_state: null }],
                },
                {
                    date: '2026-09-13',
                    blocks: [{
                        id: 3,
                        label: 'Round 4',
                        type: 'round',
                        starts_at: '2026-09-13T09:30:00+01:00',
                        ends_at: '2026-09-13T12:00:00+01:00',
                        display_order: 0,
                        target_id: 7,
                        target_state: 'live',
                        round: { id: 7, number: 4, name: 'Round 4' },
                    }],
                },
            ],
        };

        stubApi({ [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SECOND_DAY } });

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.findAll('[role="tab"]').map((tab) => tab.text())).toEqual(['12th Sat', '13th Sun']);

        // A Player opening the schedule mid-event wants the day they are
        // standing in, not the day the event started.
        expect(view.get('[data-testid="day-2026-09-13"]').text()).toContain('Round 4');
        expect(view.find('[data-testid="day-2026-09-12"]').exists()).toBe(false);

        await view.get('[data-testid="day-tab-2026-09-12"]').trigger('click');

        expect(view.get('[data-testid="day-2026-09-12"]').text()).toContain('Registration');
    });

    it('opens a round block into its pairings once the event is under way', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SCHEDULE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody({ status: 'active' }) },
        });

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.get('[data-testid="block-2"]').attributes('href')).toBe(`/events/${EVENT_SLUG}/rounds/4`);

        // Registration runs no Round, so it leads nowhere.
        expect(view.get('[data-testid="block-1"]').attributes('href')).toBeUndefined();
    });

    it('leads nowhere while the rounds are not out, rather than linking to a 404', async () => {
        const DRAFT_ROUND = {
            data: [{
                date: '2026-09-12',
                blocks: [{
                    ...SCHEDULE.data[0]!.blocks[1]!,
                    target_state: null,
                    round: { id: 4, number: 1, name: 'Round 1', status: 'draft' },
                }],
            }],
        };

        // Published, so Rounds are not shown to anybody yet.
        stubApi({
            [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SCHEDULE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const early = mountView(ScheduleView);
        await flushPromises();

        expect(early.get('[data-testid="block-2"]').attributes('href')).toBeUndefined();

        // Under way, but that Round is still a Draft: an Organiser's business
        // alone, and a 404 to everybody else.
        stubApi({
            [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: DRAFT_ROUND },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody({ status: 'active' }) },
        });

        pinia = createPinia();
        setActivePinia(pinia);
        const drafted = mountView(ScheduleView);
        await flushPromises();

        expect(drafted.get('[data-testid="block-2"]').attributes('href')).toBeUndefined();
    });

    it('opens a round block for an organiser before the event is under way', async () => {
        // Nothing moves an Event to Active by itself, and an Organiser who has
        // paired a Published Event has to be able to read the pairings.
        stubApi({
            [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SCHEDULE },
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: eventBody({
                    viewer: {
                        is_organiser: true,
                        is_lead_organiser: false,
                        is_attendee: false,
                        attendee_id: null,
                        permissions: { organise: true, register: false, manage_organisers: false },
                    },
                }),
            },
        });

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.get('[data-testid="block-2"]').attributes('href')).toBe(`/events/${EVENT_SLUG}/rounds/4`);
    });

    it('offers an organiser an item at the foot of the day, and writes the hall\'s time', async () => {
        const ORGANISING = eventBody({
            timezone: 'Europe/London',
            viewer: {
                is_organiser: true,
                is_lead_organiser: true,
                is_attendee: false,
                attendee_id: null,
                permissions: { organise: true, register: false, manage_organisers: true },
            },
        });

        const fetch = stubApi({
            [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SCHEDULE },
            [`/api/events/${EVENT_SLUG}/rounds`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: ORGANISING },
        });

        const view = mountView(ScheduleView);
        await flushPromises();

        await view.get('[data-testid="add-block"]').trigger('click');

        // The day being read is the day being added to, already filled in.
        expect((view.get('[data-testid="block-date"]').element as HTMLInputElement).value).toBe('2026-09-12');

        await view.get('[data-testid="block-label"]').setValue('Prizegiving');
        await view.get('[data-testid="block-starts"]').setValue('17:00');
        await view.get('[data-testid="block-ends"]').setValue('17:30');
        await view.get('form').trigger('submit');
        await flushPromises();

        const added = fetch.mock.calls.find(([url, init]) => String(url).endsWith('/schedule') && init?.method === 'POST')!;

        // Written with the Event's own offset, not the offset of whatever
        // machine the organiser is typing on.
        expect(JSON.parse(added[1]?.body as string)).toEqual({
            label: 'Prizegiving',
            type: 'info',
            starts_at: '2026-09-12T17:00:00+01:00',
            ends_at: '2026-09-12T17:30:00+01:00',
        });
    });

    it('offers nothing to add to a reader who does not run the event', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SCHEDULE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.find('[data-testid="add-block"]').exists()).toBe(false);
    });

    it('says an empty schedule is empty rather than showing nothing at all', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: { data: [] } } });

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.find('[data-testid="schedule-empty"]').exists()).toBe(true);
    });

    it('leaves its title to the nav, keeping it for screen readers only', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/schedule`]: { status: 200, body: SCHEDULE } });

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.get('h1').classes()).toContain('sr-only');
    });

    it('gives a schedule for a missing event the same answer as the event page', async () => {
        stubApi({});

        const view = mountView(ScheduleView);
        await flushPromises();

        expect(view.get('[data-testid="missing"]').text().toLowerCase()).not.toContain('private');
    });
});

describe('the attendee list', () => {
    it('gives an organiser a way to add an attendee, and nobody else', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES },
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: eventBody({
                    viewer: {
                        is_organiser: true,
                        is_lead_organiser: false,
                        is_attendee: false,
                        attendee_id: null,
                        permissions: { organise: true, register: false, manage_organisers: false },
                    },
                }),
            },
        });

        const organiser = mountView(AttendeesView);
        await flushPromises();

        expect(organiser.get('[data-testid="add-attendee"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/attendees/new`);

        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES },
            [`/api/events/other/attendees`]: { status: 200, body: ATTENDEES },
            [`/api/events/other`]: { status: 200, body: eventBody({ slug: 'other' }) },
        });

        const player = mountView(AttendeesView, { eventSlug: 'other' });
        await flushPromises();

        expect(player.find('[data-testid="add-attendee"]').exists()).toBe(false);

        stubApi({
            [`/api/events/gone/attendees`]: { status: 200, body: ATTENDEES },
            [`/api/events/gone`]: {
                status: 200,
                body: eventBody({
                    slug: 'gone',
                    status: 'cancelled',
                    viewer: {
                        is_organiser: true,
                        is_lead_organiser: true,
                        is_attendee: false,
                        attendee_id: null,
                        permissions: { organise: true, register: false, manage_organisers: false },
                    },
                }),
            },
        });

        const cancelled = mountView(AttendeesView, { eventSlug: 'gone' });
        await flushPromises();

        expect(cancelled.find('[data-testid="add-attendee"]').exists()).toBe(false);
    });

    it('marks a dropped team on its row, and leaves the rest unmarked', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees`]: {
                status: 200,
                body: { ...ATTENDEES, data: ATTENDEES.data.map((row) => (row.id === 10 ? { ...row, dropped_at: '2026-09-12T13:05:00Z' } : row)) },
            },
        });

        const view = mountView(AttendeesView);
        await flushPromises();

        expect(view.get('[data-testid="attendee-10"] [data-testid="dropped-10"]').text()).toBe('Dropped');
        expect(view.find('[data-testid="dropped-9"]').exists()).toBe(false);
    });

    it('shows each team with its allegiance and its players', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES } });

        const view = mountView(AttendeesView);
        await flushPromises();

        const loyalist = view.get('[data-testid="attendee-9"]');
        expect(loyalist.text()).toContain('Sons of Terra');
        expect(loyalist.text()).toContain('Ada Lovelace');
        expect(loyalist.find('[data-testid="allegiance-loyalist"]').exists()).toBe(true);

        expect(view.get('[data-testid="attendee-10"]').find('[data-testid="allegiance-traitor"]').exists()).toBe(true);
    });

    it('badges a team that has an avatar, and keeps the row\'s shape for one that has not', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES } });

        const view = mountView(AttendeesView);
        await flushPromises();

        expect(view.get('[data-testid="attendee-9"]').get('[data-testid="avatar"]').attributes('src'))
            .toBe('https://uploads.test/badge.webp');

        // The placeholder is the common case, not an error state: it holds the
        // row's shape and carries initials rather than an empty circle.
        expect(view.get('[data-testid="attendee-10"]').get('[data-testid="avatar-placeholder"]').text()).toBe('WO');
    });

    it('spends no line on a label, and searches from the placeholder alone', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES } });

        const view = mountView(AttendeesView);
        await flushPromises();

        const field = view.get('[data-testid="attendee-search"]');

        expect(field.attributes('placeholder')).toBe('Search by team, player, club or faction…');
        // The label is still in the markup, just not on screen: an input with
        // no accessible name says nothing to a screen reader.
        expect(view.get(`label[for="${field.attributes('id')}"]`).classes()).toContain('sr-only');
    });

    it('does not rely on colour alone to say which side a team is on', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES } });

        const view = mountView(AttendeesView);
        await flushPromises();

        expect(view.get('[data-testid="allegiance-loyalist"]').text()).toBe('Loyalist');
        expect(view.get('[data-testid="allegiance-traitor"]').text()).toBe('Traitor');
    });

    it('searches, and starts the results again from the first page', async () => {
        const fetch = stubApi({ [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES } });

        const view = mountView(AttendeesView);
        await flushPromises();

        await view.get('[data-testid="next-page"]').trigger('click');
        await flushPromises();

        await view.get('[data-testid="attendee-search"]').setValue('horus');
        await flushPromises();

        const last = String(fetch.mock.calls.at(-1)![0]);
        expect(last).toContain('search=horus');
        expect(last).not.toContain('page=');
    });

    it('pages through the list', async () => {
        const fetch = stubApi({ [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES } });

        const view = mountView(AttendeesView);
        await flushPromises();

        expect(view.get('[data-testid="page-position"]').text()).toBe('Page 1 of 2');

        await view.get('[data-testid="next-page"]').trigger('click');
        await flushPromises();

        expect(String(fetch.mock.calls.at(-1)![0])).toContain('page=2');
    });

    it('says nothing matched rather than looking broken', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees`]: {
                status: 200,
                body: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } },
            },
        });

        const view = mountView(AttendeesView);
        await flushPromises();

        expect(view.find('[data-testid="attendees-empty"]').exists()).toBe(true);
    });

    it('leaves its title to the nav, keeping it for screen readers only', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/attendees`]: { status: 200, body: ATTENDEES } });

        const view = mountView(AttendeesView);
        await flushPromises();

        expect(view.get('h1').classes()).toContain('sr-only');
    });
});

describe('a vote that has opened', () => {
    const ENTERED = eventBody({
        viewer: {
            is_organiser: false,
            is_lead_organiser: false,
            is_attendee: true,
            attendee_id: 9,
            permissions: { organise: false, register: false, manage_organisers: false },
        },
    });

    function poll(overrides: Record<string, unknown> = {}) {
        return {
            id: 1,
            name: 'Best Painted Army',
            type: 'painting',
            votes_per_player: 2,
            opens_at: null,
            closes_at: null,
            is_open: false,
            is_open_for_me: false,
            my_ballot: [],
            ...overrides,
        };
    }

    it('tells a Player voting is open on the screen they are already on', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/polls`]: { status: 200, body: { data: [poll({ is_open: true, is_open_for_me: true })] } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: ENTERED },
        });

        const view = mountView(EventView);
        await flushPromises();

        // Nobody should have to go looking for a vote that has a window.
        expect(view.get('[data-testid="voting-open"]').text()).toContain('Best Painted Army');
        expect(view.get('[data-testid="voting-open"]').attributes('href')).toBe(`/events/${EVENT_SLUG}/polls/1`);
    });

    it('does not announce a vote this Player cannot cast yet', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/polls`]: { status: 200, body: { data: [poll({ is_open: true, is_open_for_me: false })] } },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: ENTERED },
        });

        const view = mountView(EventView);
        await flushPromises();

        expect(view.find('[data-testid="voting-open"]').exists()).toBe(false);
    });

    it('leaves the sections to the event nav rather than listing them again', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() } });

        const view = mountView(EventView);
        await flushPromises();

        for (const link of ['schedule-link', 'rounds-link', 'attendees-link', 'polls-link', 'standings-link']) {
            expect(view.find(`[data-testid="${link}"]`).exists()).toBe(false);
        }
    });

    it('puts a player one tap from the table they are playing on', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: ENTERED },
            [`/api/events/${EVENT_SLUG}/polls`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: { data: { id: 18, table_number: 5, is_bye: false, round: { id: 4, number: 2, name: 'Round 2' }, result: { submitted_at: null, edited_at: null, is_flagged: false }, attendees: [] } } },
        });

        const view = mountView(EventView);
        await flushPromises();

        expect(view.get('[data-testid="my-game-link"]').attributes('href')).toBe(`/events/${EVENT_SLUG}/my-game`);
    });

    it('says nothing about a game that is not being played', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: ENTERED },
            [`/api/events/${EVENT_SLUG}/polls`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: { data: null } },
        });

        const view = mountView(EventView);
        await flushPromises();

        expect(view.find('[data-testid="my-game-link"]').exists()).toBe(false);
    });

    it('offers no game to play in an event that was cancelled', async () => {
        const fetch = stubApi({
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: { data: { ...ENTERED.data, status: 'cancelled' } } },
            [`/api/events/${EVENT_SLUG}/polls`]: { status: 200, body: { data: [] } },
            [`/api/events/${EVENT_SLUG}/my-game`]: { status: 200, body: { data: { id: 18, table_number: 5, is_bye: false, round: { id: 4, number: 2, name: 'Round 2' }, result: { submitted_at: null, edited_at: null, is_flagged: false }, attendees: [] } } },
        });

        const view = mountView(EventView);
        await flushPromises();

        expect(view.find('[data-testid="my-game-link"]').exists()).toBe(false);
        expect(fetch.mock.calls.some(([url]) => String(url).includes('/my-game'))).toBe(false);
    });

    it('does not go looking for a game on behalf of a reader who has not entered', async () => {
        const fetch = stubApi({ [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() } });

        const view = mountView(EventView);
        await flushPromises();

        expect(view.find('[data-testid="my-game-link"]').exists()).toBe(false);
        expect(fetch.mock.calls.some(([url]) => String(url).includes('/my-game'))).toBe(false);
    });
});

describe('the attendee detail', () => {
    it('goes back to the list, which the standings can now arrive here without', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/attendees/9`]: { status: 200, body: ATTENDEE } });

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        expect(view.get('[data-testid="back-to-attendees"]').attributes('href'))
            .toBe(`/events/${EVENT_SLUG}/attendees`);
    });

    it('shows the players and the faction each of them brings', async () => {
        stubApi({ [`/api/events/${EVENT_SLUG}/attendees/9`]: { status: 200, body: ATTENDEE } });

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        expect(view.get('[data-testid="attendee-name"]').text()).toBe('Sons of Terra');
        expect(view.get('[data-testid="avatar-placeholder"]').text()).toBe('ST');
        expect(view.find('[data-testid="allegiance-loyalist"]').exists()).toBe(true);

        // One Player at a time, tabbed by name: the tab says who, the panel
        // says what they brought.
        expect(view.get('[data-testid="player-tab-12"]').text()).toBe('Ada Lovelace');
        expect(view.get('[data-testid="member-12"]').text()).toContain('Imperial Fists');
        expect(view.find('[data-testid="member-13"]').exists()).toBe(false);

        await view.get('[data-testid="player-tab-13"]').trigger('click');

        expect(view.get('[data-testid="member-13"]').text()).toContain('Faction not chosen');
    });

    it('shows a revealed army list, so an opponent can prepare against it', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees/9`]: {
                status: 200,
                body: {
                    data: {
                        ...ATTENDEE.data,
                        members: [
                            { id: 12, name: 'Ada Lovelace', faction: { id: 3, name: 'Imperial Fists' }, army_list_locked: true, army_list: 'Legion Tactical Squad, 10 models' },
                            { id: 13, name: 'Grace Hopper', faction: null, army_list_locked: true, army_list: null },
                        ],
                    },
                },
            },
        });

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        expect(view.get('[data-testid="army-list-12"]').text()).toContain('Legion Tactical Squad');

        await view.get('[data-testid="player-tab-13"]').trigger('click');

        // Locked with nothing in it is a Player who submitted an empty list,
        // not a list being withheld.
        expect(view.get('[data-testid="army-list-13"]').text()).toContain('No list');
    });

    it('does not pretend an unrevealed list is missing, it says it is not out yet', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees/9`]: {
                status: 200,
                body: {
                    data: {
                        ...ATTENDEE.data,
                        members: [
                            { id: 12, name: 'Ada Lovelace', faction: { id: 3, name: 'Imperial Fists' }, army_list_locked: true },
                            { id: 13, name: 'Grace Hopper', faction: null, army_list_locked: false },
                        ],
                    },
                },
            },
        });

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        expect(view.get('[data-testid="lists-not-revealed"]').text()).toContain('not been revealed');
        expect(view.find('[data-testid="army-list-12"]').exists()).toBe(false);

        // Who is still holding the team up is not a secret, and is the only
        // thing anyone can act on while the lists are closed.
        await view.get('[data-testid="player-tab-13"]').trigger('click');

        expect(view.get('[data-testid="member-13"]').text()).toContain('List not submitted');
    });

    it('lets an organiser open a held-up team\'s lists and reopen one player\'s', async () => {
        const ORGANISER = eventBody({
            viewer: {
                is_organiser: true,
                is_lead_organiser: true,
                is_attendee: false,
                attendee_id: null,
                permissions: { organise: true, register: false, manage_organisers: true },
            },
        });

        const fetch = stubApi({
            [`/api/events/${EVENT_SLUG}/attendees/9/army-lists/reveal`]: { status: 200, body: ATTENDEE },
            [`/api/events/${EVENT_SLUG}/attendees/9/members/12/army-list/unlock`]: { status: 200, body: { data: {} } },
            [`/api/events/${EVENT_SLUG}/attendees/9`]: {
                status: 200,
                body: {
                    data: {
                        ...ATTENDEE.data,
                        // Held up by a partner who never submitted, so nobody
                        // sees the lists — the Organiser included.
                        members: [
                            { id: 12, name: 'Ada Lovelace', faction: { id: 3, name: 'Imperial Fists' }, army_list_locked: true },
                            { id: 13, name: 'Grace Hopper', faction: null, army_list_locked: false },
                        ],
                    },
                },
            },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: ORGANISER },
        });

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        await view.get('[data-testid="reveal-army-lists"]').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([url]) => String(url).endsWith('/attendees/9/army-lists/reveal'))).toBe(true);

        // Only a locked list has anything to reopen, which is a fact about
        // that Player's panel rather than about the panel being closed.
        await view.get('[data-testid="player-tab-13"]').trigger('click');
        expect(view.find('[data-testid="member-13"]').exists()).toBe(true);
        expect(view.find('[data-testid="unlock-13"]').exists()).toBe(false);

        await view.get('[data-testid="player-tab-12"]').trigger('click');
        await view.get('[data-testid="unlock-12"]').trigger('click');
        await flushPromises();

        expect(fetch.mock.calls.some(([url]) => String(url).endsWith('/members/12/army-list/unlock'))).toBe(true);
    });

    it('marks a team that has been dropped, and nothing on one still in', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees/9`]: {
                status: 200,
                body: { data: { ...ATTENDEE.data, dropped_at: '2026-09-12T13:05:00Z' } },
            },
        });

        const dropped = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        expect(dropped.get('[data-testid="attendee-dropped"]').text()).toBe('Dropped');

        stubApi({ [`/api/events/${EVENT_SLUG}/attendees/10`]: { status: 200, body: { data: { ...ATTENDEE.data, id: 10, dropped_at: null } } } });

        const staying = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '10' });
        await flushPromises();

        expect(staying.find('[data-testid="attendee-dropped"]').exists()).toBe(false);
    });

    it('gives an organiser a pencil to the attendee\'s edit screen', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees/9`]: { status: 200, body: ATTENDEE },
            [`/api/events/${EVENT_SLUG}`]: {
                status: 200,
                body: eventBody({
                    viewer: {
                        is_organiser: true,
                        is_lead_organiser: false,
                        is_attendee: false,
                        attendee_id: null,
                        permissions: { organise: true, register: false, manage_organisers: false },
                    },
                }),
            },
        });

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        const pencil = view.get('[data-testid="edit-attendee"]');

        expect(pencil.attributes('href')).toBe(`/events/${EVENT_SLUG}/attendees/9/edit`);
        expect(pencil.text()).toBe('Edit attendee');
        expect(pencil.find('svg').exists()).toBe(true);
    });

    it('offers no organiser controls to a reader who does not run the event', async () => {
        stubApi({
            [`/api/events/${EVENT_SLUG}/attendees/9`]: { status: 200, body: ATTENDEE },
            [`/api/events/${EVENT_SLUG}`]: { status: 200, body: eventBody() },
        });

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '9' });
        await flushPromises();

        expect(view.find('[data-testid="reveal-army-lists"]').exists()).toBe(false);
        expect(view.find('[data-testid="unlock-12"]').exists()).toBe(false);
        expect(view.find('[data-testid="edit-attendee"]').exists()).toBe(false);
    });

    it('answers a team that is not there the same way as a missing event', async () => {
        stubApi({});

        const view = mountView(AttendeeView, { eventSlug: EVENT_SLUG, attendeeId: '404' });
        await flushPromises();

        const notice = view.get('[data-testid="missing"]').text().toLowerCase();

        expect(notice).toContain('not found');
        expect(notice).not.toContain('private');
    });
});
