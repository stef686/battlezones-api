<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { fetchEvent, organiserMayChange } from '@/api/events';
import { fetchFlags } from '@/api/flags';
import { keys } from '@/api/keys';
import { fetchRound, fetchRounds, type Pairing } from '@/api/rounds';
import { conflictingGame, correctGameResult, submitResult, type Scores } from '@/api/results';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import AppLinkRow from '@/components/AppLinkRow.vue';
import InviteCaptainForm from '@/components/InviteCaptainForm.vue';
import MissingNotice from '@/components/MissingNotice.vue';
import OutstandingInvites from '@/components/OutstandingInvites.vue';
import PairNextRound from '@/components/PairNextRound.vue';
import PublishAllRoundsCard from '@/components/PublishAllRoundsCard.vue';
import PublishEventCard from '@/components/PublishEventCard.vue';
import ResultScoreInputs from '@/components/ResultScoreInputs.vue';
import { useEventPulse } from '@/composables/useEventPulse';
import { useSessionStore } from '@/stores/session';

const props = defineProps<{ eventSlug: string }>();

const client = useApiClient();
const queryClient = useQueryClient();
const session = useSessionStore();

const { data: event, isPending: eventPending } = useQuery({
  queryKey: computed(() => keys.event(props.eventSlug)),
  queryFn: () => fetchEvent(client, props.eventSlug),
  retry: false,
});

/**
 * A reader without the permission is told the page is not there.
 *
 * The same answer as an Event that does not exist, for the same reason: the
 * existence of an Organiser screen for someone else's Event is not this
 * reader's business.
 */
const mayOrganise = computed(() => event.value?.viewer?.permissions.organise === true);
const forbidden = computed(() => event.value !== undefined && !mayOrganise.value);

useEventPulse(() => props.eventSlug, computed(() => event.value?.status === 'active'));

const { data: rounds } = useQuery({
  queryKey: computed(() => keys.rounds(props.eventSlug)),
  queryFn: () => fetchRounds(client, props.eventSlug),
  enabled: mayOrganise,
  retry: false,
});

/**
 * Open disputes are counted here so the queue is somewhere an Organiser is
 * sent, rather than somewhere they have to remember to go and look.
 */
const { data: flags } = useQuery({
  queryKey: computed(() => keys.flags(props.eventSlug)),
  queryFn: () => fetchFlags(client, props.eventSlug),
  enabled: mayOrganise,
  retry: false,
});

const disputed = computed(() => (flags.value ?? []).length);

/**
 * The shape of the Event, said in the row that leads to it: the Game System it
 * is played under and how many Players make up a party.
 */
const formatState = computed(() => {
  const loaded = event.value;

  if (loaded === undefined) {
    return '';
  }

  const system = loaded.game_system?.name ?? 'No game system';

  return `${system} · ${loaded.attendee_size > 1 ? `teams of ${loaded.attendee_size}` : 'singles'}`;
});

/** The Round being played, as the API names it: not always the latest Live one. */
const live = computed(() => (rounds.value ?? []).find((round) => round.is_current) ?? null);

/**
 * A Round paired and not yet published: until it is, Players have nothing new
 * to play, so it is what the Rounds row leads to and says is outstanding.
 */
const draft = computed(() => (rounds.value ?? []).find((round) => round.status === 'draft') ?? null);

/**
 * The Round being played is read in full so the row that leads to it can say
 * how many tables are still out, and so its Byes can be scored here.
 */
const { data: liveDetail } = useQuery({
  queryKey: computed(() => keys.round(props.eventSlug, live.value?.id ?? 0)),
  queryFn: () => fetchRound(client, props.eventSlug, live.value!.id),
  enabled: computed(() => mayOrganise.value && live.value !== null),
  retry: false,
});

/** Whether the Round being played has been read, so its tables can be counted. */
const liveRead = computed(() => liveDetail.value !== undefined);

const outstanding = computed(() => (liveDetail.value?.games ?? [])
  .filter((game) => !game.is_bye && game.result.submitted_at === null)
  .sort(byTable));

/**
 * Where the Round being played has got to, said in the row that leads to it:
 * how many tables are still out, or that they have all reported.
 */
const roundState = computed(() => {
  if (live.value === null) {
    return draft.value === null ? 'Nothing being played' : `${title(draft.value)} · draft, not published`;
  }

  const roundCount = event.value?.round_count ?? null;
  const progress = roundCount === null ? title(live.value) : `${title(live.value)} of ${roundCount}`;

  // Until the Round has been read nothing is known about its tables, and
  // "all reported" would be a claim rather than a count.
  const reported = !liveRead.value
    ? null
    : outstanding.value.length === 0 ? 'all reported' : `${outstanding.value.length} to go`;

  // A result reopened after the next Round was paired still holds things
  // up, so the Draft is added to what the Round being played owes rather
  // than said in its place.
  return [progress, reported, draft.value === null ? null : `${title(draft.value)} draft`]
    .filter((part) => part !== null)
    .join(' · ');
});

/**
 * Where the Rounds row leads: a Draft waiting to be published first; else the
 * Round being played, already filtered to the Games still to report when
 * there are any, since chasing those is why an Organiser taps it mid-round.
 */
const roundsLink = computed(() => {
  if (draft.value !== null) {
    return { name: 'round', params: { eventSlug: props.eventSlug, roundId: draft.value.id } };
  }

  if (live.value === null) {
    return { name: 'rounds', params: { eventSlug: props.eventSlug } };
  }

  // Filtered unless the Round is known to be fully reported: the Round
  // screen drops the filter by itself when nothing is outstanding, so the
  // safe side of not knowing yet is to ask for it.
  return {
    name: 'round',
    params: { eventSlug: props.eventSlug, roundId: live.value.id },
    query: liveRead.value && outstanding.value.length === 0 ? {} : { outstanding: '1' },
  };
});

const problem = ref<string | null>(null);

function byTable(left: Pairing, right: Pairing): number {
  if (left.is_bye !== right.is_bye) {
    return left.is_bye ? 1 : -1;
  }

  return (left.table_number ?? 0) - (right.table_number ?? 0);
}

function title(round: { number: number; name: string | null }): string {
  return round.name ?? `Round ${round.number}`;
}

/**
 * A Bye's scores as entered, keyed by Game: null until every column holds a
 * number. A Bye has no opponent to agree them with, so an Organiser enters them.
 */
const byeScores = ref<Record<number, Scores | null>>({});
const scoringBye = ref<number | null>(null);

/**
 * The Byes whose points have been written.
 *
 * Entering a Bye's points changes nothing else on the screen — the win was
 * counted when the Round was paired — so without saying so the save leaves no
 * trace, and an Organiser walks away not knowing whether it took.
 */
const savedByes = ref<number[]>([]);

/**
 * The API tells a late Player to flag the Result. An Organiser corrects one
 * instead, which saving again now does.
 */
const BYE_CONFLICT = 'Somebody else entered this result first. Save again to correct it.';

async function scoreBye(pairing: Pairing): Promise<void> {
  const scores = byeScores.value[pairing.id];

  if (scores === null || scores === undefined || session.viewer === null) {
    return;
  }

  scoringBye.value = pairing.id;
  problem.value = null;
  savedByes.value = savedByes.value.filter((id) => id !== pairing.id);

  try {
    // The first entry is the Bye's Result, submitted like any other; once it
    // is in, a change to it is a Correction.
    if (pairing.result.submitted_at === null) {
      const outcome = await submitResult(client, props.eventSlug, pairing.id, scores, session.viewer.id);

      if (outcome.status === 'conflict') {
        problem.value = BYE_CONFLICT;
      }
    } else {
      await correctGameResult(client, props.eventSlug, pairing.id, scores);
    }

    await queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug) });
    await queryClient.invalidateQueries({ queryKey: keys.standings(props.eventSlug) });

    if (problem.value === null) {
      savedByes.value = [...savedByes.value, pairing.id];
    }
  } catch (caught) {
    if (conflictingGame(caught) !== null) {
      // Reread the Round, so the Bye is known to have its Result and the
      // next save corrects it rather than losing the same race again.
      await queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug) });
      problem.value = BYE_CONFLICT;
    } else {
      problem.value = caught instanceof ApiError ? caught.message : 'Those scores could not be saved.';
    }
  } finally {
    scoringBye.value = null;
  }
}

/** Settings, the format, Bye scores and Invites all write, so a Cancelled Event offers none of them. */
const mayChange = computed(() => organiserMayChange(event.value));

/** An Invite asks somebody to enter, so a finished Event has nothing to invite them to. */
const mayInvite = computed(() => mayChange.value && event.value?.status !== 'completed');

/** Byes in the Round being played, which are what an Organiser has to score. */
const byes = computed(() => (mayChange.value ? liveDetail.value?.games ?? [] : []).filter((game) => game.is_bye));
</script>

<template>
  <main class="mx-auto flex w-full max-w-md flex-col gap-5 p-5">
    <p
      v-if="eventPending"
      class="text-muted-foreground-1"
    >
      Loading…
    </p>

    <MissingNotice
      v-else-if="forbidden || event === undefined"
      thing="page"
    />

    <template v-else>
      <h1 class="sr-only">
        Run the event
      </h1>

      <!-- Until it is published nobody else can find the Event, so getting
           it out of Draft is the first thing on the hub while it is one. -->
      <PublishEventCard
        v-if="event.status === 'draft'"
        :event="event"
      />

      <!-- Settings are touched once before an Event and pairings every ten
           minutes during it, so they are linked from here rather than run
           from here. Edge to edge as a list group, the way My team reads: a
           way through to other screens, not panels beside the running of the
           Round below them. -->
      <ul
        class="-mx-5 divide-y divide-card-divider border-b border-t border-card-line"
        :class="{ '-mt-5': event.status !== 'draft' }"
      >
        <AppLinkRow
          v-if="mayChange"
          :to="{ name: 'event-settings', params: { eventSlug: props.eventSlug } }"
          label="Event settings"
          value="Name, dates, venue"
          testid="settings-link"
        />

        <!-- What the Event *is*, as against what it is called: the shape a
             Player enters at, and the columns they are scored on. -->
        <AppLinkRow
          v-if="mayChange"
          :to="{ name: 'event-format', params: { eventSlug: props.eventSlug } }"
          label="Event format"
          :value="formatState"
          testid="format-link"
        />

        <!-- What is holding up the next Round is the question an Organiser
             is standing there asking, so the row says it rather than making
             them open the Round to find out. -->
        <AppLinkRow
          :to="roundsLink"
          label="Rounds"
          :value="roundState"
          :outstanding="draft !== null || outstanding.length > 0"
          testid="rounds-link"
        />

        <AppLinkRow
          :to="{ name: 'flags', params: { eventSlug: props.eventSlug } }"
          label="Disputed results"
          :value="disputed > 0 ? `${disputed} waiting` : 'None'"
          :outstanding="disputed > 0"
          testid="flags-link"
        />
      </ul>

      <!-- Beside the Rounds row it adds to. Its own rules say when it is
           offered; a Round Robin's Organiser sees it beside Publish all. -->
      <PairNextRound
        v-if="rounds !== undefined"
        :event="event"
        :rounds="rounds"
      />

      <!-- A Round Robin's pairings never wait on results, so its Organiser
           may put the whole schedule out at once. -->
      <PublishAllRoundsCard
        v-if="mayChange && event.pairing_format === 'round_robin' && rounds !== undefined"
        :event-slug="props.eventSlug"
        :rounds="rounds"
        :round-count="event.round_count ?? null"
      />

      <!-- A Bye has nobody to agree a result with, so its scores are entered
           here. The win itself was awarded when the Round was paired. -->
      <section
        v-for="bye in byes"
        :key="bye.id"
        :data-testid="`bye-${bye.id}`"
        class="flex flex-col gap-3 rounded-xl border border-card-line bg-card p-5 shadow-2xs"
      >
        <h2 class="text-xs font-medium uppercase tracking-widest text-muted-foreground">
          Bye · {{ bye.attendees[0]?.name }}
        </h2>
        <p class="text-sm text-muted-foreground-1">
          Counted as a win already. Enter the scores they are credited with.
        </p>

        <ResultScoreInputs
          v-model="byeScores[bye.id]"
          :score-types="liveDetail?.score_types ?? []"
          :attendees="bye.attendees"
        />

        <AppButton
          :data-testid="`save-bye-${bye.id}`"
          :disabled="scoringBye === bye.id || !byeScores[bye.id]"
          block
          @click="scoreBye(bye)"
        >
          {{ scoringBye === bye.id ? 'Saving…' : 'Save scores' }}
        </AppButton>

        <p
          v-if="savedByes.includes(bye.id)"
          :data-testid="`bye-saved-${bye.id}`"
          role="status"
          class="text-sm text-success"
        >
          Saved. They are counted in the standings.
        </p>
      </section>

      <AppAlert
        v-if="problem"
        data-testid="organise-problem"
        tone="error"
      >
        {{ problem }}
      </AppAlert>

      <!-- Below the running of the Round: inviting is done before an Event
           and between Rounds, scoring a Bye while one is being played. Keyed
           by Event, so moving to another Event's hub starts it afresh. -->
      <InviteCaptainForm
        v-if="mayInvite"
        :key="props.eventSlug"
        :event-slug="props.eventSlug"
        :is-draft="event.status === 'draft'"
      />

      <OutstandingInvites
        v-if="mayInvite"
        :key="`invites-${props.eventSlug}`"
        :event-slug="props.eventSlug"
        :time-zone="event.timezone"
      />
    </template>
  </main>
</template>
