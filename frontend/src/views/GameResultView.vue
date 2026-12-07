<script setup lang="ts">
/**
 * An Organiser's screen for one Game's Result.
 *
 * A Game with no Result is submitted from here exactly as its Players would
 * submit it: the first submission wins, whoever makes it, so an Organiser
 * entering a Result for a table that never reported closes the Game to a
 * later Player submission rather than being overwritten by one.
 */
import { ChevronLeft } from 'lucide-vue-next';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { fetchEvent } from '@/api/events';
import { keys } from '@/api/keys';
import { acceptsFirstResult, conflictingGame, fetchGame, submitResult, type Game, type Scores } from '@/api/results';
import { tableLabel } from '@/api/rounds';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import GameScoreTable from '@/components/GameScoreTable.vue';
import MissingNotice from '@/components/MissingNotice.vue';
import ResultScoreInputs from '@/components/ResultScoreInputs.vue';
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
 * Somebody else submitted first. Their Result stands, so it is what the
 * screen shows, with the reason, rather than a form for a Result already in.
 */
async function showStanding(stored: Game): Promise<void> {
  await settle(stored);
  problem.value = ORGANISER_CONFLICT;
}

async function submit(): Promise<void> {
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
        {{ hasResult ? 'Result' : 'Enter the result' }}
      </h1>

      <AppAlert
        v-if="problem"
        data-testid="game-result-problem"
        tone="error"
      >
        {{ problem }}
      </AppAlert>

      <!-- A Result already in is shown as it stands. Someone may have got
           there first, which the alert above says. -->
      <div
        v-if="hasResult"
        data-testid="game-result-current"
      >
        <GameScoreTable
          :attendees="game.attendees"
          :columns="game.score_types"
        />
      </div>

      <!-- An Organiser can read a Game before the API would take its
           Result; a form then could only fail, so the screen says why. -->
      <p
        v-else-if="!accepting"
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
        <ResultScoreInputs
          v-model="scores"
          :score-types="game.score_types"
          :attendees="game.attendees"
        />

        <AppButton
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
