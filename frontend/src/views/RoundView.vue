<script setup lang="ts">
/**
 * One Round's pairings, and the way to every other Round.
 *
 * This is where the Rounds tab lands, so it carries the moving between Rounds
 * that a list used to: the Round's name centred, a chevron either side. A
 * Player checking what they played last round is one tap from it rather than
 * one tap back to a menu and one tap in again.
 *
 * The search filters what is already on screen rather than asking the API for
 * it. A Round is at most a few dozen Games, they are already in hand, and a
 * hall's wifi is the wrong place to spend a request per keystroke.
 */
import { ChevronLeft, ChevronRight, Repeat } from 'lucide-vue-next';
import { useQuery } from '@tanstack/vue-query';
import { computed, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { fetchEvent, organiserMayChange } from '@/api/events';
import { keys } from '@/api/keys';
import { fetchStandings, placesOf } from '@/api/standings';
import { byNumber, fetchRound, fetchRounds, listedColumns, roundTitle, tableLabel, type Pairing, type RoundSummary } from '@/api/rounds';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import DraftRoundActions from '@/components/DraftRoundActions.vue';
import GameScoreTable from '@/components/GameScoreTable.vue';
import LiveRoundActions from '@/components/LiveRoundActions.vue';
import MissingNotice from '@/components/MissingNotice.vue';
import SwitchField from '@/components/SwitchField.vue';
import TextField from '@/components/TextField.vue';
import { useEventPulse } from '@/composables/useEventPulse';
import { useOpponentSwap } from '@/composables/useOpponentSwap';

const props = defineProps<{ eventSlug: string; roundId: string }>();

const client = useApiClient();
const route = useRoute();
const router = useRouter();
const roundId = computed(() => Number(props.roundId));

const { data: event, isPending: eventPending } = useQuery({
  queryKey: computed(() => keys.event(props.eventSlug)),
  queryFn: () => fetchEvent(client, props.eventSlug),
  retry: false,
});

useEventPulse(() => props.eventSlug, computed(() => event.value?.status === 'active'));

const { data: round, isPending, error } = useQuery({
  queryKey: computed(() => keys.round(props.eventSlug, roundId.value)),
  queryFn: () => fetchRound(client, props.eventSlug, roundId.value),
  retry: false,
});

/**
 * The Round's neighbours. Read from the same cached list the Rounds tab
 * resolved through, so arriving by chevron costs nothing.
 */
const { data: rounds } = useQuery({
  queryKey: computed(() => keys.rounds(props.eventSlug)),
  queryFn: () => fetchRounds(client, props.eventSlug),
  retry: false,
});

/**
 * Whether the cards say where each team stands: for an Organiser reviewing a
 * Swiss Draft, the one format paired from the Standings, so they can see the
 * Pairing keeps equal scores together. Not on Round 1 — nobody has played,
 * and every Attendee would read as joint first.
 */
const showsPlaces = computed(() => event.value?.viewer?.permissions.organise === true
  && event.value.pairing_format === 'swiss'
  && round.value?.status === 'draft'
  && round.value.number > 1);

const { data: standings, isPending: standingsPending } = useQuery({
  queryKey: computed(() => keys.standings(props.eventSlug)),
  queryFn: () => fetchStandings(client, props.eventSlug),
  enabled: showsPlaces,
  retry: false,
});

const places = computed(() => showsPlaces.value && standings.value !== undefined ? placesOf(standings.value) : undefined);

// A Draft Round and a Round that does not exist both answer 404 to a Player.
const missing = computed(() => error.value instanceof ApiError && error.value.kind === 'not_found');

const title = computed(() => round.value === undefined ? 'Round' : roundTitle(round.value));

/**
 * Whether this reader acts on the Round as well as reads it. Players are never
 * sent a Draft; an Organiser of a Cancelled Event is, and only reads it.
 */
const mayChange = computed(() => organiserMayChange(event.value));

/**
 * Whether a Live Round may go back to Draft: nobody has played on it, and on
 * a Round Robin — which may publish every Round at once — it is the latest
 * Live one, since they come down from the latest back. The API still decides;
 * this only keeps the button off a Round it would always refuse.
 */
const mayUnpublish = computed(() => {
  const shown = round.value;

  if (!mayChange.value || shown?.status !== 'live' || shown.games.some((game) => game.result.submitted_at !== null)) {
    return false;
  }

  if (event.value?.pairing_format !== 'round_robin') {
    return true;
  }

  // Until the Rounds are read there is no knowing whether a later one is
  // Live, and an earlier Round would only be refused.
  return rounds.value !== undefined
    && !rounds.value.some((other) => other.status === 'live' && other.number > shown.number);
});

/**
 * Why the API would not unpublish the Round, held here rather than by the
 * button: the Round read again after a refusal often no longer offers it.
 * Cleared on moving to another Round, which it says nothing about.
 */
const unpublishProblem = ref<string | null>(null);

watch(roundId, () => {
  unpublishProblem.value = null;
});

/** A publish or a pairing again on its way, which the picking waits for. */
const actionsWriting = ref(false);

/**
 * Swapping opponents happens on the cards themselves, so the Organiser picks
 * from the very list they are reviewing — search included, to find one team
 * in a large field.
 */
const swap = useOpponentSwap(() => props.eventSlug, roundId, actionsWriting);

const swapping = computed({
  get: () => swap.active.value,
  set: (on: boolean) => (on ? swap.start() : swap.finish()),
});

// A Round that stops being a Draft — published elsewhere, or another Round
// opened by chevron — has nothing left to swap.
watch(() => [roundId.value, round.value?.status, mayChange.value], () => {
  if (round.value?.status !== 'draft' || !mayChange.value) {
    swap.finish();
  }
});

// Pairing again replaces the Games, so a pick can point at one that is gone.
// A swap clears its own pick; this catches every other way the Games change.
watch(() => round.value?.games, () => swap.cancel());

/** A tap on a card picks it while swapping, and opens the Game otherwise. */
function cardAttributes(pairing: Pairing): Record<string, unknown> {
  if (swap.active.value) {
    return {
      type: 'button',
      'data-testid': `select-game-${pairing.id}`,
      'aria-pressed': swap.selected.value === pairing.id,
      disabled: swap.sending.value || actionsWriting.value,
      onClick: () => swap.pick(pairing.id),
    };
  }

  return {
    to: { name: 'game', params: { eventSlug: props.eventSlug, gameId: pairing.id } },
    'data-testid': `open-game-${pairing.id}`,
  };
}

const ordered = computed(() => byNumber(rounds.value ?? []));
const position = computed(() => ordered.value.findIndex((sibling) => sibling.id === roundId.value));

const previous = computed<RoundSummary | null>(() => position.value < 0 ? null : ordered.value[position.value - 1] ?? null);
const next = computed<RoundSummary | null>(() => position.value < 0 ? null : ordered.value[position.value + 1] ?? null);

/**
 * The search is deliberately not cleared when the Round changes: a Player
 * following one team through the Event holds the filter and walks the
 * chevrons. The empty state names what was searched for, so a Round that team
 * did not play in explains itself rather than reading as a Round with no Games.
 */
const search = ref('');

/**
 * How far a Live Round has got, for whoever runs the Event: the Games still
 * without a Result, of every Game played at a table. A Bye has nobody to
 * report it and its scores are entered on the organise hub, so it is counted
 * neither way.
 */
const reporting = computed(() => {
  if (event.value?.viewer?.permissions.organise !== true || round.value?.status !== 'live') {
    return null;
  }

  const tables = round.value.games.filter((game) => !game.is_bye);

  return { total: tables.length, outstanding: tables.filter((game) => game.result.submitted_at === null).length };
});

/**
 * Whether the list is down to the Games still to report. Held in the address
 * (`?outstanding=1`), so the organise hub can send an Organiser here to chase
 * them, and a reload or Back keeps what they chose. It stops mattering the
 * moment the last one is in — the switch goes, and so must the filter.
 */
const onlyOutstanding = computed({
  get: () => route.query.outstanding === '1',
  set: (on: boolean) => {
    const query = { ...route.query, outstanding: on ? '1' : undefined };

    void router.replace({ query });
  },
});

const filteringOutstanding = computed(() => onlyOutstanding.value && (reporting.value?.outstanding ?? 0) > 0);

/** Byes first would bury the tables; they are listed after them. */
const pairings = computed(() => [...(round.value?.games ?? [])]
  .sort(byTable)
  .filter((pairing) => !filteringOutstanding.value || (!pairing.is_bye && pairing.result.submitted_at === null))
  .filter(matchesSearch));

const nothingMatched = computed(() => (round.value?.games.length ?? 0) > 0 && pairings.value.length === 0);

function matchesSearch(pairing: Pairing): boolean {
  const term = search.value.trim().toLowerCase();

  return term === '' || names(pairing).some((name) => name.toLowerCase().includes(term));
}

function byTable(left: Pairing, right: Pairing): number {
  if (left.is_bye !== right.is_bye) {
    return left.is_bye ? 1 : -1;
  }

  return (left.table_number ?? 0) - (right.table_number ?? 0);
}

function names(pairing: Pairing): string[] {
  return pairing.attendees.map((attendee) => attendee.name);
}

/**
 * The score column the cards carry: the Event's primary one, and only it.
 *
 * Read from the Round rather than from the scores in hand: a Game nobody has
 * played yet carries no scores at all, and inferring the column from what was
 * entered would leave it blank instead of showing what it is waiting for.
 *
 * The rest are not dropped, only not listed — an Event can be scored on half
 * a dozen columns, and a Player scanning a hall wants the number that was
 * played for, not the whole scoresheet. The Game screen has room for the lot.
 */
const columns = computed(() => listedColumns(round.value?.score_types ?? []));

</script>

<template>
  <!-- Tighter above and between than the other screens: the Round is a list
       read at arm's length in a hall, and every line the chrome takes is a
       Game the reader has to scroll for. -->
  <main class="mx-auto flex w-full max-w-md flex-col gap-3 px-5 pt-4 pb-5">
    <!-- The Event decides how the cards are drawn (sides, an Organiser's
         controls), and on a Swiss Draft the Standings add places to them, so
         they wait for those too rather than reflowing when they land. A
         failed read stops nobody: it is no longer pending. -->
    <p
      v-if="isPending || eventPending || (showsPlaces && standingsPending)"
      class="text-muted-foreground-1"
    >
      Loading the pairings…
    </p>

    <MissingNotice
      v-else-if="missing"
      thing="round"
    />

    <p
      v-else-if="error"
      data-testid="round-error"
      role="alert"
      class="text-destructive"
    >
      {{ (error as ApiError).message }}
    </p>

    <template v-else-if="round">
      <!-- The name is centred between the chevrons rather than pushed left,
           so the two ways out of the Round are equally weighted and the thumb
           finds either without looking. -->
      <!-- Pulled in by the padding the chevrons carry, rather than by taking
           that padding off them: it is there to give a thumb something to hit
           on a moving train, and the space it costs the layout is bought back
           here instead. -->
      <header class="-my-1 flex items-center justify-between gap-2">
        <!-- Both chevrons are always drawn, greyed where there is no Round
             that way. An arrow that vanishes at the ends moves the name
             sideways and leaves a Player guessing whether they have reached
             the first Round or the control simply is not there; a dead arrow
             says "this is the end" without moving anything. The dead one is
             hidden from a screen reader rather than announced as a disabled
             link, because silence already says there is nowhere to go. -->
        <RouterLink
          v-if="previous"
          :to="{ name: 'round', params: { eventSlug: props.eventSlug, roundId: previous.id } }"
          data-testid="previous-round"
          :aria-label="`Go to ${roundTitle(previous)}`"
          class="rounded-lg p-2 text-primary hover:text-primary-hover focus:text-primary-hover focus:outline-hidden"
        >
          <ChevronLeft class="size-6 shrink-0" />
        </RouterLink>
        <span
          v-else
          data-testid="previous-round"
          aria-hidden="true"
          class="rounded-lg p-2 text-muted-foreground"
        >
          <ChevronLeft class="size-6 shrink-0" />
        </span>

        <span class="flex min-w-0 flex-col items-center gap-1">
          <h1
            data-testid="round-name"
            class="truncate text-base font-bold tracking-tight text-foreground"
          >
            {{ title }}
          </h1>
          <span
            v-if="round.status === 'draft'"
            data-testid="draft-badge"
            class="inline-flex shrink-0 items-center rounded-full border border-border px-2.5 py-1 text-xs font-medium uppercase tracking-wide text-muted-foreground-1"
          >
            Draft
          </span>
        </span>

        <RouterLink
          v-if="next"
          :to="{ name: 'round', params: { eventSlug: props.eventSlug, roundId: next.id } }"
          data-testid="next-round"
          :aria-label="`Go to ${roundTitle(next)}`"
          class="rounded-lg p-2 text-primary hover:text-primary-hover focus:text-primary-hover focus:outline-hidden"
        >
          <ChevronRight class="size-6 shrink-0" />
        </RouterLink>
        <span
          v-else
          data-testid="next-round"
          aria-hidden="true"
          class="rounded-lg p-2 text-muted-foreground"
        >
          <ChevronRight class="size-6 shrink-0" />
        </span>
      </header>

      <DraftRoundActions
        v-if="mayChange && round.status === 'draft'"
        v-model:swapping="swapping"
        v-model:writing="actionsWriting"
        :event-slug="props.eventSlug"
        :round="round"
        :swappable="event?.pairing_format !== 'round_robin'"
        :swap-sending="swap.sending.value"
      />

      <LiveRoundActions
        v-if="mayUnpublish"
        v-model:problem="unpublishProblem"
        :event-slug="props.eventSlug"
        :round="round"
      />

      <AppAlert
        v-if="unpublishProblem !== null"
        data-testid="live-actions-problem"
        tone="error"
      >
        {{ unpublishProblem }}
      </AppAlert>

      <!-- What an Organiser standing in the hall is chasing: which tables have
           not reported. The cards gain no label for it — Players read these
           too — so the list filters down to them instead. -->
      <div
        v-if="reporting !== null && reporting.total > 0"
        class="flex items-center justify-between gap-3"
      >
        <p
          data-testid="report-summary"
          class="text-sm text-muted-foreground-1"
        >
          {{ reporting.outstanding === 0 ? `All ${reporting.total} reported` : `${reporting.outstanding} of ${reporting.total} still to report` }}
        </p>
        <SwitchField
          v-if="reporting.outstanding > 0"
          v-model="onlyOutstanding"
          label="Show only those"
          testid="only-outstanding"
        />
      </div>

      <!-- The placeholder carries what a label and a hint used to, because
           this is one field on a screen whose whole job is the list beneath
           it. The label is still there for a screen reader, just not on
           screen. -->
      <TextField
        v-if="round.games.length > 0"
        v-model="search"
        label="Search by team name"
        label-hidden
        type="search"
        placeholder="Search by team name…"
        testid="game-search"
      />

      <p
        v-if="round.games.length === 0"
        data-testid="pairings-empty"
        class="text-muted-foreground-1"
      >
        No pairings in this round.
      </p>

      <p
        v-else-if="nothingMatched"
        data-testid="pairings-unmatched"
        class="text-muted-foreground-1"
      >
        {{ filteringOutstanding ? 'No team still to report' : 'No team in this round' }} matches “{{ search.trim() }}”.
      </p>

      <!-- One block per Game rather than one row: a Game is a table, two teams
           and a scoreline, and a single divided list flattened all three into
           a line that a Player had to parse rather than read. Nothing is
           drawn around them — the gap between the blocks separates them, and
           on a phone a run of boxed cards is chrome the scoreline has to be
           read through. They keep the screen's own gutters, so the names
           start on the same line the search field does.

           A rule between them rather than a gap alone: with the scores pinned
           to one edge, a Player following a column down the screen needs to
           see where one Game's two teams end and the next Game's begin. It
           divides rather than boxes — no line above the first or below the
           last, which would read as a frame again. -->
      <ul
        v-else
        data-testid="pairings"
        class="flex flex-col divide-y divide-card-divider"
      >
        <li
          v-for="pairing in pairings"
          :key="pairing.id"
          :data-testid="`pairing-${pairing.id}`"
          class="py-3"
        >
          <!-- The whole card is the target rather than a link tucked inside
               it: a Player looking for what their opponent brought is aiming
               at a card across a hall, not at a word on one. -->
          <!-- While swapping, the same card is a button that picks it: ringed
               once picked, and lit for a moment once a swap has changed it. -->
          <component
            :is="swap.active.value ? 'button' : RouterLink"
            v-bind="cardAttributes(pairing)"
            class="block w-full rounded-lg text-left transition-colors focus:outline-hidden focus-visible:bg-background-1"
            :class="{
              'ring-2 ring-primary': swap.active.value && swap.selected.value === pairing.id,
              'bg-surface': swap.changed.value.includes(pairing.id),
            }"
          >
            <!-- The table number leads, because it is what somebody crossing a
                 hall is looking for. What state the Game is in sits opposite it,
                 where a reader scanning down the cards finds it in one column. -->
            <header class="flex items-center justify-between gap-3 py-2">
              <span class="flex min-w-0 items-center gap-1.5">
                <!-- Where the Game is and whether it is done are both labels
                     rather than running text: they are the two facts a reader
                     crossing a hall picks a card out by, and set on their own
                     ground they are found without reading the row. -->
                <span
                  data-testid="pairing-table"
                  class="game-label"
                >
                  {{ tableLabel(pairing) }}
                </span>

                <!-- Beside the table, because it qualifies the pairing rather
                     than reporting on it: an Organiser scanning a Draft reads
                     "table 5, and these two have met" in one go. Rendered on the
                     key being present, which the API sends to nobody else — it
                     is not a Player's screen hiding something. -->
                <span
                  v-if="pairing.is_rematch"
                  data-testid="pairing-rematch"
                  class="inline-flex shrink-0 items-center text-muted-foreground"
                >
                  <Repeat class="size-3.5 shrink-0" />
                  <!-- The icon carries no name of its own, and "these two have
                       already met" is not a thing to leave to a glyph. -->
                  <span class="sr-only">Rematch</span>
                </span>
              </span>

              <span
                v-if="pairing.result.submitted_at"
                data-testid="pairing-finished"
                class="game-label shrink-0"
              >
                Finished
              </span>
            </header>

            <!-- The initials are dropped here and only here: the same three
                 columns repeat down every Game in the Round, so naming them
                 once per card is noise a Player reads past. They stay in the
                 markup for a screen reader, which has no such run to read. -->
            <GameScoreTable
              :attendees="pairing.attendees"
              :columns="columns"
              variant="listing"
              :allegiances="event?.requires_allegiance === true"
              :places="places"
            />
          </component>
        </li>
      </ul>

      <!-- Pinned above the tab bar, where the thumb already is: what the
           next tap does, and the way out. -->
      <div
        v-if="swap.active.value"
        data-testid="swap-bar"
        class="sticky bottom-[calc(3.5rem+env(safe-area-inset-bottom))] z-30 -mx-5 flex items-center justify-between gap-3 border-t border-card-line bg-navbar px-5 py-3"
      >
        <p
          v-if="swap.problem.value !== null"
          data-testid="swap-problem"
          role="alert"
          class="min-w-0 text-sm text-destructive"
        >
          {{ swap.problem.value }}
        </p>
        <p
          v-else
          role="status"
          class="min-w-0 text-sm text-foreground"
        >
          {{ swap.sending.value ? 'Swapping…' : swap.selected.value === null ? 'Pick two games to swap opponents' : 'Pick a second game' }}
        </p>

        <AppButton
          v-if="swap.selected.value !== null"
          data-testid="swap-cancel"
          variant="ghost"
          size="sm"
          @click="swap.cancel()"
        >
          Cancel
        </AppButton>
        <AppButton
          v-else
          data-testid="swap-done"
          variant="ghost"
          size="sm"
          @click="swap.finish()"
        >
          Done
        </AppButton>
      </div>
    </template>
  </main>
</template>
