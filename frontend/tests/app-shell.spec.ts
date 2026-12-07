import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Router } from 'vue-router';

import { createApiClient } from '@/api';
import { InMemoryTokenStorage } from '@/api/token-storage';
import App from '@/App.vue';
import AppShell from '@/components/AppShell.vue';
import { formatDateRange } from '@/lib/dates';
import { createAppRouter } from '@/router';
import { useSessionStore } from '@/stores/session';

const EVENT_SLUG = 'london-grand-tournament';

function eventBody(overrides: Record<string, unknown> = {}) {
    return {
        data: {
            id: 1,
            name: 'London Grand Tournament',
            slug: EVENT_SLUG,
            description: 'A two-day Horus Heresy doubles event.',
            status: 'published',
            timezone: 'Europe/London',
            starts_at: '2026-09-12T09:00:00Z',
            ends_at: '2026-09-13T18:00:00Z',
            max_attendees: 32,
            attendee_size: 2,
            requires_allegiance: true,
            registration_closes_at: null,
            attendees_count: 18,
            is_full: false,
            banner: null,
            game_system: { id: 1, name: 'The Horus Heresy', slug: 'horus-heresy' },
            venue: { name: 'The Hall', address: null, city: null, country: null },
            documents: [],
            viewer: null,
            ...overrides,
        },
    };
}

function stubEvent(body: unknown = eventBody()) {
    vi.stubGlobal(
        'fetch',
        vi.fn(() =>
            Promise.resolve({
                ok: true,
                status: 200,
                headers: new Headers(),
                json: () => Promise.resolve(body),
            }),
        ),
    );
}

let router: Router;
let pinia: ReturnType<typeof createPinia>;
let queryClient: QueryClient;

/** The whole app, which is where a route's chrome is decided. */
function mountApp() {
    return mount(App, {
        global: {
            plugins: [pinia, router, [VueQueryPlugin, { queryClient }]],
        },
    });
}

function mountShell() {
    return mount(AppShell, {
        slots: { default: '<p data-testid="screen">a screen</p>' },
        global: {
            plugins: [pinia, router, [VueQueryPlugin, { queryClient }]],
        },
    });
}

beforeEach(() => {
    window.localStorage.clear();
    pinia = createPinia();
    setActivePinia(pinia);
    queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    router = createAppRouter();
    createApiClient(router, { baseUrl: 'https://api.test', storage: new InMemoryTokenStorage() });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('the app shell', () => {
    it('draws the screen it is given', async () => {
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        expect(mountShell().get('[data-testid="screen"]').text()).toBe('a screen');
    });

    it('carries the tab bar on an event screen and on one with no event at all', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        expect(mountShell().find('[data-testid="tab-bar"]').exists()).toBe(true);

        await router.push('/login');
        await flushPromises();

        expect(mountShell().find('[data-testid="tab-bar"]').exists()).toBe(true);
    });

    it('keeps all four slots whoever is looking', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.findAll('[data-testid^="tab-"]').map((slot) => slot.attributes('data-testid')))
            .toEqual(['tab-bar', 'tab-home', 'tab-events', 'tab-messages', 'tab-account']);
    });

    it('telegraphs the screens that do not exist yet rather than pretending they work', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        for (const slot of ['home', 'events', 'messages']) {
            const inert = view.get(`[data-testid="tab-${slot}"]`);

            expect(inert.attributes('aria-disabled')).toBe('true');
            expect(inert.attributes('href')).toBeUndefined();
            expect(inert.attributes('tabindex')).toBe('-1');
        }
    });

    it('routes a signed-out viewer to sign in from the avatar', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const account = view.get('[data-testid="tab-account"]');

        expect(account.attributes('href')).toBe('/login');
        expect(account.text()).toContain('Sign in');
    });

    it('names the signed-in viewer on the avatar', async () => {
        stubEvent();
        useSessionStore().viewer = {
            id: 4,
            public_name: 'Ada Lovelace',
            email: 'ada@example.test',
            is_claimed: true,
            email_verified: true,
            unread_notifications_count: 0,
        };

        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const account = view.get('[data-testid="tab-account"]');

        expect(account.attributes('href')).toBeUndefined();
        expect(account.text()).toContain('Ada Lovelace');
        expect(account.element.tagName).toBe('BUTTON');
        expect(account.attributes('aria-haspopup')).toBe('dialog');
        expect(account.attributes('aria-expanded')).toBe('false');
    });

    it('shows at every width, since it is the only way to the account drawer', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.get('[data-testid="tab-bar"]').classes().some((name) => name.endsWith(':hidden'))).toBe(false);
    });

    it('shows the slots as icons alone, keeping their labels for screen readers', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        for (const slot of ['home', 'events', 'messages', 'account']) {
            expect(view.get(`[data-testid="tab-${slot}"] span`).classes()).toContain('sr-only');
        }
    });

    it('draws an icon in every slot', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        for (const slot of ['home', 'events', 'messages', 'account']) {
            expect(view.get(`[data-testid="tab-${slot}"] svg`).attributes('aria-hidden')).toBe('true');
        }
    });

    it.each(['/login', '/forgot-password'])('stays under a signed-out viewer on %s, so signing in is not a dead end', async (path) => {
        await router.push(path);
        await router.isReady();

        const view = mountApp();
        await flushPromises();

        expect(view.find('[data-testid="tab-bar"]').exists()).toBe(true);
        expect(view.get('[data-testid="tab-account"]').attributes('href')).toBe('/login');
    });

    it('is absent from a screen reached with a token, which opts out of chrome', async () => {
        await router.push('/invites/an-invite-token');
        await router.isReady();

        const view = mountApp();
        await flushPromises();

        expect(view.find('[data-testid="tab-bar"]').exists()).toBe(false);
    });
});

describe('the event nav', () => {
    it('sits under the header on a screen that belongs to an event', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const html = view.html();

        expect(view.find('[data-testid="event-nav"]').exists()).toBe(true);
        expect(html.indexOf('event-header')).toBeLessThan(html.indexOf('event-nav'));
    });

    it('stays off a screen that belongs to no event', async () => {
        stubEvent();
        await router.push('/login');
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.find('[data-testid="event-nav"]').exists()).toBe(false);
    });

    it('pins to the top while the header scrolls away behind it', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.get('[data-testid="event-nav"]').classes()).toContain('sticky');
        expect(view.get('[data-testid="event-header"]').classes()).not.toContain('sticky');
    });
});

describe('the event header', () => {
    it('says a draft event is hidden from everyone but its Organisers', async () => {
        stubEvent(eventBody({ status: 'draft' }));
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const banner = view.get('[data-testid="event-header-visibility"]');
        expect(banner.text()).toBe('Draft — only Organisers can see this event');
        expect(banner.classes()).toContain('text-warning');
    });

    it('tells everyone a cancelled event was called off, when, and why', async () => {
        const cancelledAt = '2026-09-01T10:00:00Z';
        stubEvent(eventBody({ status: 'cancelled', cancelled_at: cancelledAt, cancellation_reason: 'The venue flooded.' }));
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const banner = view.get('[data-testid="event-header-visibility"]');
        expect(banner.text()).toBe(`Cancelled on ${formatDateRange(cancelledAt, null, 'Europe/London')}`);
        expect(banner.classes()).toContain('text-warning');
        expect(view.get('[data-testid="event-header-cancellation-reason"]').text()).toBe('The venue flooded.');
    });

    it('says only when a cancelled event was called off where no reason was given', async () => {
        stubEvent(eventBody({ status: 'cancelled', cancelled_at: '2026-09-01T10:00:00Z', cancellation_reason: null }));
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.get('[data-testid="event-header-visibility"]').text()).toContain('Cancelled on');
        expect(view.find('[data-testid="event-header-cancellation-reason"]').exists()).toBe(false);
    });

    it('says nothing about who can see an event everyone can', async () => {
        stubEvent(eventBody({ status: 'published' }));
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.find('[data-testid="event-header-visibility"]').exists()).toBe(false);
    });

    it('names the event on a screen that belongs to one', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.get('[data-testid="event-header-name"]').text()).toBe('London Grand Tournament');
    });

    it('stays off a screen that belongs to no event', async () => {
        stubEvent();
        await router.push('/login');
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.find('[data-testid="event-header"]').exists()).toBe(false);
    });

    it('carries the game system and the dates alongside the name', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.get('[data-testid="event-header-game-system"]').text()).toBe('The Horus Heresy');
        expect(view.get('[data-testid="event-header-dates"]').text()).toContain('Sep');
    });

    it('leaves out a line the event has nothing to fill it with', async () => {
        stubEvent(eventBody({ game_system: null, starts_at: null, ends_at: null }));
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.find('[data-testid="event-header-game-system"]').exists()).toBe(false);
        expect(view.find('[data-testid="event-header-dates"]').exists()).toBe(false);
        expect(view.get('[data-testid="event-header-name"]').text()).toBe('London Grand Tournament');
    });

    it('stays out of the way of an event that cannot be read', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(() =>
                Promise.resolve({
                    ok: false,
                    status: 404,
                    headers: new Headers(),
                    json: () => Promise.resolve({ message: 'Not Found.' }),
                }),
            ),
        );

        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.find('[data-testid="event-header"]').exists()).toBe(false);
    });

    it('hangs the banner behind the type, without changing what colour the type is', async () => {
        stubEvent(eventBody({ banner: { large: 'https://cdn.test/large.webp', small: 'https://cdn.test/small.webp' } }));
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const banner = view.get('[data-testid="event-header-banner"]');

        expect(banner.attributes('src')).toBe('https://cdn.test/large.webp');
        expect(banner.attributes('alt')).toBe('');
        expect(view.get('[data-testid="event-header-name"]').classes()).toContain('text-event-header-foreground');
    });

    it('stays flat for an event with no banner, which is what it was built for', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.find('[data-testid="event-header-banner"]').exists()).toBe(false);
        expect(view.find('.event-header-scrim-bottom').exists()).toBe(true);
    });

    it('runs under the status bar, clearing it with the type rather than the background', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const inset = 'pt-[env(safe-area-inset-top)]';

        expect(view.get('[data-testid="event-header"]').classes()).toContain(inset);
        expect(view.element.className).not.toContain(inset);
    });

    it('scrolls away with the page rather than pinning', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const classes = view.get('[data-testid="event-header"]').classes();

        expect(classes).not.toContain('fixed');
        expect(classes).not.toContain('sticky');
    });

    it('scrims both ends, so the overlay reads over whatever ends up behind it', async () => {
        stubEvent();
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const header = view.get('[data-testid="event-header"]');

        expect(header.find('.event-header-scrim-top').exists()).toBe(true);
        expect(header.find('.event-header-scrim-bottom').exists()).toBe(true);
    });
});

describe('an event colour', () => {
    function primaryOn(element: { attributes: (name: string) => string | undefined }): string {
        return element.attributes('style') ?? '';
    }

    it('paints the event screens, header and nav included, in the colour the organiser chose', async () => {
        stubEvent(eventBody({ colour: '#2563eb' }));
        await router.push(`/events/${EVENT_SLUG}/standings`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        const scope = view.get('[data-testid="event-colour-scope"]');

        expect(primaryOn(scope)).toContain('--primary-500: oklch(');
        expect(scope.find('[data-testid="event-header"]').exists()).toBe(true);
        expect(scope.find('[data-testid="event-nav"]').exists()).toBe(true);
        expect(scope.find('[data-testid="screen"]').exists()).toBe(true);
    });

    it('leaves the tab bar the platform colour, since it is not the event\'s', async () => {
        stubEvent(eventBody({ colour: '#2563eb' }));
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(view.get('[data-testid="event-colour-scope"]').find('[data-testid="tab-bar"]').exists()).toBe(false);
    });

    it('changes nothing on an event without one', async () => {
        stubEvent(eventBody({ colour: null }));
        await router.push(`/events/${EVENT_SLUG}`);
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(primaryOn(view.get('[data-testid="event-colour-scope"]'))).not.toContain('--primary');
    });

    it('changes nothing on a screen that belongs to no event', async () => {
        await router.push('/login');
        await router.isReady();

        const view = mountShell();
        await flushPromises();

        expect(primaryOn(view.get('[data-testid="event-colour-scope"]'))).not.toContain('--primary');
    });
});
