<script setup lang="ts">
/**
 * An Organiser's screen for one Game's Result.
 *
 * A Game with no Result is submitted from here exactly as its Players would
 * submit it: the first submission wins, whoever makes it, so an Organiser
 * entering a Result for a table that never reported closes the Game to a
 * later Player submission rather than being overwritten by one.
 *
 * A Game with a Result is corrected here, from the stored scores. An open
 * flag on it is shown above them with its own Close flag: correcting does
 * not close a flag, and closing one needs no correction, so the two stay
 * separate actions, as the API keeps them.
 */
import { ChevronLeft } from 'lucide-vue-next';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { fetchEvent } from '@/api/events';
import { keys } from '@/api/keys';
import { resolveFlag } from '@/api/flags';
import { acceptsFirstResult, conflictingGame, correctGameResult, fetchGame, submitResult, type Game, type Scores } from '@/api/results';
import { tableLabel } from '@/api/rounds';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import MissingNotice from '@/components/MissingNotice.vue';
import ResultScoreInputs from '@/components/ResultScoreInputs.vue';
import SelectField from '@/components/SelectField.vue';
import { dayAndTimeIn } from '@/lib/dates';
import { useSessionStore } from '@/stores/session';

const props = defineProps<{ eventSlug: string; gameId: string }>();

const client = useApiClient();
const queryClient = useQueryClient();
const router = useRouter();
const session = useSessionStore();
const gameId = computed(() => Number(props.gameId));

const { data: event, isPending: eventPending, error: eventError } = useQuery({
  queryKey: computed(() => keys.event(props.eventSlug)),
  queryFn: () => fetchEvent(client, props.eventSlug),
  retry: false,
});

/**
 * Only an Organiser enters a Result here. Anyone else is told the screen is
 * not there, in the same words as a Game that does not exist.
 */
const mayOrganise = computed(() => event.value?.viewer?.permissions.organise === true);

const { data: game, isPending: gamePending, error: gameError } = useQuery({
  queryKey: computed(() => keys.game(props.eventSlug, gameId.value)),
  queryFn: () => fetchGame(client, props.eventSlug, gameId.value),
  enabled: mayOrganise,
  retry: false,
});

const isPending = computed(() => eventPending.value || (mayOrganise.value && gamePending.value));

const missing = computed(() => {
  if (eventError.value instanceof ApiError && eventError.value.kind === 'not_found') {
    return true;
  }

  if (event.value !== undefined && !mayOrganise.value) {
    return true;
  }

  return gameError.value instanceof ApiError && gameError.value.kind === 'not_found';
});

const failure = computed(() => {
  const caught = eventError.value ?? gameError.value ?? null;

  if (caught === null) {
    return null;
  }

  return caught instanceof ApiError ? caught.message : 'That could not be loaded.';
});

const hasResult = computed(() => game.value?.result.submitted_at != null);

/** Whether the API would take a first Result for this Game now. */
const accepting = computed(() => game.value !== undefined && acceptsFirstResult(game.value, event.value?.status));

/**
 * The API tells a late Player to flag the Result. An Organiser corrects one
 * rather than flagging it to themselves, so they are told what happened.
 */
const ORGANISER_CONFLICT = 'Somebody else entered this result first. It stands as shown.';

/** The Result as entered, or null until every input holds a number. */
const scores = ref<Scores | null>(null);
const submitting = ref(false);

/**
 * Who goes through should a Knockout correction leave the Game level: asked
 * with the scores, because a level Result cannot be recorded while the next
 * Round waits on someone for the slot. Starts from who goes through now.
 */
const asksWhoGoesThrough = computed(() => hasResult.value && game.value?.advancing != null);
const advancingIfLevel = ref('');

watch(game, (loaded) => {
  if (advancingIfLevel.value === '' && loaded?.advancing?.attendee_id != null) {
    advancingIfLevel.value = String(loaded.advancing.attendee_id);
  }
}, { immediate: true });

const advancingOptions = computed(() => (game.value?.attendees ?? [])
  .map((attendee) => ({ value: String(attendee.id), label: attendee.name })));
const problem = ref<string | null>(null);

/**
 * Hold the Game as it now stands, and retire what its Result changes.
 */
async function settle(stored: Game): Promise<void> {
  queryClient.setQueryData(keys.game(props.eventSlug, stored.id), stored);
  await queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug) });
  await queryClient.invalidateQueries({ queryKey: keys.standings(props.eventSlug) });
}

/**
 * Somebody else submitted first. Their Result stands, so the screen turns to
 * correcting it, from their scores, with the reason said.
 */
async function showStanding(stored: Game): Promise<void> {
  await settle(stored);
  problem.value = ORGANISER_CONFLICT;
}

/** The open flag, which the API sends an Organiser alone. */
const flag = computed(() => game.value?.result.flag ?? null);

/** When the flag was raised, as the hall's clock read it, with the day. */
const flaggedAt = computed(() => {
  const at = flag.value?.flagged_at ?? null;

  return at === null ? null : dayAndTimeIn(at, event.value?.timezone ?? 'UTC');
});

const closingFlag = ref(false);
const flagClosed = ref(false);

async function closeFlag(): Promise<void> {
  if (game.value === undefined || closingFlag.value) {
    return;
  }

  closingFlag.value = true;
  problem.value = null;

  try {
    await resolveFlag(client, props.eventSlug, game.value.id);
    flagClosed.value = true;
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'The flag could not be closed.';
  } finally {
    // Reread either way: a failure may mean a co-Organiser closed it from the
    // Flags queue, and the screen should stop offering a flag that is gone.
    await queryClient.invalidateQueries({ queryKey: keys.game(props.eventSlug, game.value.id) });
    await queryClient.invalidateQueries({ queryKey: keys.flags(props.eventSlug) });
    await queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug) });
    closingFlag.value = false;
  }
}

/**
 * Save the corrected scores. An open flag stays open: an Organiser who has
 * decided it closes it themselves.
 */
async function correct(): Promise<void> {
  if (game.value === undefined || scores.value === null) {
    return;
  }

  submitting.value = true;
  problem.value = null;

  try {
    const corrected = await correctGameResult(
      client,
      props.eventSlug,
      game.value.id,
      scores.value,
      asksWhoGoesThrough.value && advancingIfLevel.value !== '' ? Number(advancingIfLevel.value) : null,
    );

    await settle(corrected);
    await queryClient.invalidateQueries({ queryKey: keys.flags(props.eventSlug) });
    await router.push({ name: 'game', params: { eventSlug: props.eventSlug, gameId: corrected.id } });
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'That could not be saved.';
  } finally {
    submitting.value = false;
  }
}

async function submit(): Promise<void> {
  if (hasResult.value) {
    await correct();

    return;
  }

  if (game.value === undefined || scores.value === null || session.viewer === null) {
    return;
  }

  submitting.value = true;
  problem.value = null;

  try {
    const outcome = await submitResult(client, props.eventSlug, game.value.id, scores.value, session.viewer.id);

    if (outcome.status === 'conflict') {
      await showStanding(outcome.game);

      return;
    }

    await settle(outcome.game);
    await router.push({ name: 'game', params: { eventSlug: props.eventSlug, gameId: outcome.game.id } });
  } catch (caught) {
    const standing = conflictingGame(caught);

    if (standing !== null) {
      await showStanding(standing);
    } else {
      problem.value = caught instanceof ApiError ? caught.message : 'That could not be sent.';
    }
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <main class="mx-auto flex w-full max-w-md flex-col gap-4 p-5">
    <p
      v-if="isPending"
      class="text-muted-foreground-1"
    >
      Loading the game…
    </p>

    <MissingNotice
      v-else-if="missing"
      thing="game"
    />

    <p
      v-else-if="failure"
      data-testid="game-result-error"
      role="alert"
      class="text-destructive"
    >
      {{ failure }}
    </p>

    <template v-else-if="game">
      <!-- The Event nav does not reach a Game, let alone its Result, so the
           way back is to the Game this screen was opened from. -->
      <RouterLink
        :to="{ name: 'game', params: { eventSlug: props.eventSlug, gameId: game.id } }"
        data-testid="back-to-game"
        class="inline-flex items-center gap-x-1 self-start text-sm font-medium text-muted-foreground-1 hover:text-foreground focus:text-foreground focus:outline-hidden"
      >
        <ChevronLeft class="size-4 shrink-0" />
        Back to {{ tableLabel(game) }}
      </RouterLink>

      <h1 class="text-xl font-semibold tracking-tight text-foreground">
        {{ hasResult ? 'Correct the result' : 'Enter the result' }}
      </h1>

      <AppAlert
        v-if="problem"
        data-testid="game-result-problem"
        tone="error"
      >
        {{ problem }}
      </AppAlert>

      <!-- Above the inputs, because it is what the correction is deciding. -->
      <section
        v-if="hasResult && flag"
        data-testid="open-flag"
        class="flex flex-col gap-2 rounded-xl border border-card-line bg-card p-5 shadow-2xs"
      >
        <h2 class="text-xs font-medium uppercase tracking-widest text-muted-foreground">
          Flagged by {{ flag.flagged_by.name }}
          <template v-if="flag.flagged_at && flaggedAt">
            · <time :datetime="flag.flagged_at">{{ flaggedAt }}</time>
          </template>
        </h2>
        <p
          class="text-sm"
          :class="flag.reason ? 'text-foreground' : 'text-muted-foreground'"
        >
          {{ flag.reason || 'No reason was given.' }}
        </p>
      </section>

      <AppAlert
        v-if="flagClosed"
        data-testid="flag-closed"
        tone="success"
      >
        The flag is closed. The scores are as they were.
      </AppAlert>

      <!-- An Organiser can read a Game before the API would take its
           Result; a form then could only fail, so the screen says why. -->
      <p
        v-if="!hasResult && !accepting"
        data-testid="game-result-not-open"
        class="text-sm text-muted-foreground-1"
      >
        A result can be entered once its round is live and the event is under way.
      </p>

      <form
        v-else
        data-testid="game-result-form"
        class="flex flex-col gap-4 rounded-xl border border-card-line bg-card p-5 shadow-2xs"
        novalidate
        @submit.prevent="submit"
      >
        <!-- Remounted when the Game gains a Result, so a correction starts
             from the scores that stand rather than from what was typed. -->
        <ResultScoreInputs
          :key="hasResult ? 'correct' : 'submit'"
          v-model="scores"
          :score-types="game.score_types"
          :attendees="game.attendees"
          :seeded="hasResult"
        />

        <SelectField
          v-if="asksWhoGoesThrough"
          v-model="advancingIfLevel"
          label="If it ends level, who goes through?"
          hint="Only used if the result is a draw on every ranked score."
          :options="advancingOptions"
          testid="advancing-if-level"
        />

        <div
          v-if="hasResult"
          class="flex gap-3"
        >
          <AppButton
            type="submit"
            data-testid="save-correction"
            :disabled="submitting || scores === null"
            class="flex-1"
          >
            {{ submitting ? 'Saving…' : 'Save correction' }}
          </AppButton>

          <AppButton
            v-if="flag"
            data-testid="close-flag"
            variant="secondary"
            :disabled="closingFlag"
            class="flex-1"
            @click="closeFlag"
          >
            {{ closingFlag ? 'Closing…' : 'Close flag' }}
          </AppButton>
        </div>

        <AppButton
          v-else
          type="submit"
          data-testid="submit-result"
          :disabled="submitting || scores === null"
          block
        >
          {{ submitting ? 'Submitting…' : 'Submit result' }}
        </AppButton>
      </form>
    </template>
  </main>
</template>
