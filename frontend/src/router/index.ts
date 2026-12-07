import { createRouter, createWebHistory, type RouteLocationNormalized, type RouteRecordRaw } from 'vue-router';

import { useApiClient } from '@/api';
import { useSessionStore } from '@/stores/session';

declare module 'vue-router' {
    interface RouteMeta {
        /** Readable without a session at all. */
        public?: boolean;
        /**
         * Drawn inside the app shell. Off for the screens that are reached
         * with a credential in the URL rather than from inside an Event:
         * there is no Event to head, and a session to name only afterwards.
         */
        chrome?: boolean;
        /**
         * Reachable by an unclaimed session wherever it is, because it is part
         * of getting a password onto the account rather than a place to roam.
         */
        unclaimed?: boolean;
    }
}

/**
 * Placeholder until there is a home screen: the Event page is the hub
 * everything else hangs off, so it is the least wrong landing. Signing in
 * lands on the same Event, so the slug is shared rather than repeated.
 */
export const LANDING_EVENT_SLUG = 'gftw-christmas-doubles-2026';

const routes: RouteRecordRaw[] = [
    {
        path: '/',
        redirect: { name: 'event', params: { eventSlug: LANDING_EVENT_SLUG } },
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('@/views/LoginView.vue'),
        meta: { public: true, unclaimed: true },
    },
    {
        path: '/forgot-password',
        name: 'forgot-password',
        component: () => import('@/views/ForgotPasswordView.vue'),
        meta: { public: true, unclaimed: true },
    },
    {
        // The API mails this one with `?token=&email=`, so the path carries no
        // parameters of its own and stays stable for deep linking.
        path: '/reset-password',
        name: 'reset-password',
        component: () => import('@/views/ResetPasswordView.vue'),
        meta: { public: true, unclaimed: true, chrome: false },
    },
    {
        // Top-level and stable: an Invite link has to survive being emailed,
        // forwarded, and later claimed by a Universal Links association, which
        // cannot cover a token nested under an Event.
        path: '/invites/:token',
        name: 'invite',
        component: () => import('@/views/InviteView.vue'),
        props: true,
        meta: { public: true, unclaimed: true, chrome: false },
    },
    {
        // Emailed after the Event, opened on a device that may never have
        // signed in: the token is the whole credential, so this is public and
        // stays reachable from a restricted session too.
        path: '/feedback/:token',
        name: 'feedback',
        component: () => import('@/views/FeedbackView.vue'),
        props: true,
        meta: { public: true, unclaimed: true, chrome: false },
    },
    {
        path: '/claim',
        name: 'claim',
        component: () => import('@/views/ClaimView.vue'),
        meta: { public: true, unclaimed: true, chrome: false },
    },
    {
        // Top-level rather than under /events/, where any word could be a
        // slug. Signed in and claimed: it names no Event, so the guard sends
        // an unclaimed account to Claim.
        path: '/organising',
        name: 'organising',
        component: () => import('@/views/OrganisingView.vue'),
    },
    {
        // Signed in and claimed: the guard sends a guest to login and an
        // unclaimed account to Claim, since `new` is no Event of theirs.
        path: '/events/new',
        name: 'create-event',
        component: () => import('@/views/CreateEventView.vue'),
    },
    {
        path: '/events/:eventSlug',
        name: 'event',
        component: () => import('@/views/EventView.vue'),
        props: true,
        meta: { public: true },
    },
    {
        path: '/events/:eventSlug/schedule',
        name: 'schedule',
        component: () => import('@/views/ScheduleView.vue'),
        props: true,
        meta: { public: true },
    },
    {
        path: '/events/:eventSlug/attendees',
        name: 'attendees',
        component: () => import('@/views/AttendeesView.vue'),
        props: true,
        meta: { public: true },
    },
    {
        // A fixed segment, so it outranks the Attendee id beside it.
        path: '/events/:eventSlug/attendees/new',
        name: 'attendee-add',
        component: () => import('@/views/AddAttendeeView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/attendees/:attendeeId',
        name: 'attendee',
        component: () => import('@/views/AttendeeView.vue'),
        props: true,
        meta: { public: true },
    },
    {
        // Hung off the Attendee it edits rather than off the organiser hub:
        // an Organiser reaches it from that Attendee's page, and the later
        // Players, Delete and Drop controls belong to the same screen.
        path: '/events/:eventSlug/attendees/:attendeeId/edit',
        name: 'attendee-edit',
        component: () => import('@/views/EditAttendeeView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/rounds',
        name: 'rounds',
        component: () => import('@/views/RoundsView.vue'),
        props: true,
        meta: { public: true },
    },
    {
        path: '/events/:eventSlug/rounds/:roundId',
        name: 'round',
        component: () => import('@/views/RoundView.vue'),
        props: true,
        meta: { public: true },
    },
    {
        // Hung off the Event rather than off the Round, exactly as the API
        // is: a Game carries the Round it belongs to, so nesting it under one
        // would put a number in the URL that nothing reads.
        path: '/events/:eventSlug/games/:gameId',
        name: 'game',
        component: () => import('@/views/GameView.vue'),
        props: true,
        meta: { public: true },
    },
    {
        // An Organiser's screen for a Game's Result. Not public: only an
        // Organiser enters one here, and anyone else is told it is not there.
        path: '/events/:eventSlug/games/:gameId/result',
        name: 'game-result',
        component: () => import('@/views/GameResultView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/organise',
        name: 'organise',
        component: () => import('@/views/OrganiseView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/organise/settings',
        name: 'event-settings',
        component: () => import('@/views/EventSettingsView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/organise/format',
        name: 'event-format',
        component: () => import('@/views/EventFormatView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/organise/flags',
        name: 'flags',
        component: () => import('@/views/FlagsView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/register',
        name: 'register',
        component: () => import('@/views/RegisterView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/my-team',
        name: 'my-team',
        component: () => import('@/views/MyTeamView.vue'),
        props: true,
    },
    {
        // One screen per thing an entry is made of, hung off the hub rather
        // than stacked on it: a Player in a hall is looking for one of them.
        path: '/events/:eventSlug/my-team/details',
        name: 'my-team-details',
        component: () => import('@/views/TeamDetailsView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/my-team/faction',
        name: 'my-team-faction',
        component: () => import('@/views/MyFactionView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/my-team/list',
        name: 'my-team-list',
        component: () => import('@/views/MyArmyListView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/my-team/partner',
        name: 'my-team-partner',
        component: () => import('@/views/PartnerView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/my-team/painting',
        name: 'my-team-painting',
        component: () => import('@/views/PaintedArmyView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/my-game',
        name: 'my-game',
        component: () => import('@/views/MyGameView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/polls',
        name: 'polls',
        component: () => import('@/views/PollsView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/polls/:pollId',
        name: 'poll',
        component: () => import('@/views/PollView.vue'),
        props: true,
    },
    {
        path: '/events/:eventSlug/standings',
        name: 'standings',
        component: () => import('@/views/StandingsView.vue'),
        props: true,
        meta: { public: true },
    },
];

export function createAppRouter() {
    const router = createRouter({
        history: createWebHistory(),
        routes,
    });

    /**
     * One guard, two questions: is there a session, and is it allowed here.
     *
     * The restricted mode for an unclaimed account lives here rather than in
     * each screen. A screen that re-checks is a screen that can forget to, and
     * the rule — your own Event, plus the way out of restriction — is the same
     * everywhere.
     */
    router.beforeEach(async (to) => {
        const client = useApiClient();

        if (!client.isAuthenticated()) {
            if (to.meta.public === true) {
                return true;
            }

            // Where they were going, so login can put them back there rather than
            // dropping them on a home screen they did not ask for.
            return { name: 'login', query: { redirect: to.fullPath } };
        }

        const session = useSessionStore();

        // On a cold load the profile has not arrived yet, and an unclaimed
        // account that is not known to be unclaimed is not confined at all.
        // The guard is the thing that has to know, so the guard waits.
        if (session.viewer === null) {
            await session.load(client);
        }

        if (!session.isUnclaimed || to.meta.unclaimed === true) {
            return true;
        }

        return isTheirOwnEvent(to, session.invite?.eventSlug) ? true : { name: 'claim' };
    });

    return router;
}

/**
 * An unclaimed session is confined to the Event it was invited to. Anything
 * without an Event in its path is a public surface by definition, so it is not
 * theirs either.
 */
function isTheirOwnEvent(to: RouteLocationNormalized, eventSlug: string | undefined): boolean {
    return typeof eventSlug === 'string' && to.params.eventSlug === eventSlug;
}

export { routes };
