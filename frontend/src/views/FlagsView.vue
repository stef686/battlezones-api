<script setup lang="ts">
import { ChevronLeft } from 'lucide-vue-next';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';
import { RouterLink } from 'vue-router';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { fetchEvent, organiserMayChange } from '@/api/events';
import { fetchFlags, resolveFlag, type ResultFlag } from '@/api/flags';
import { keys } from '@/api/keys';
import { correctGameResult, type Scores } from '@/api/results';
import { fetchScoreTypes } from '@/api/score-types';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import MissingNotice from '@/components/MissingNotice.vue';
import ResultScoreInputs from '@/components/ResultScoreInputs.vue';

const props = defineProps<{ eventSlug: string }>();

const client = useApiClient();
const queryClient = useQueryClient();

const { data: event, isPending: eventPending } = useQuery({
  queryKey: computed(() => keys.event(props.eventSlug)),
  queryFn: () => fetchEvent(client, props.eventSlug),
  retry: false,
});

/**
 * A reader without the permission is told the page is not there — the same
 * answer as an Event that does not exist, and for the same reason.
 */
const mayOrganise = computed(() => event.value?.viewer?.permissions.organise === true);
const forbidden = computed(() => event.value !== undefined && !mayOrganise.value);

/** A Cancelled Event's disputes are still read here, but none can be settled. */
const mayChange = computed(() => organiserMayChange(event.value));

const { data: flags } = useQuery({
  queryKey: computed(() => keys.flags(props.eventSlug)),
  queryFn: () => fetchFlags(client, props.eventSlug),
  enabled: mayOrganise,
  retry: false,
});

/**
 * The columns a correction is entered in. The flags list carries no Score
 * Types, so they are read once for the Event rather than per flag.
 */
const { data: scoreTypes, isError: scoreTypesFailed } = useQuery({
  queryKey: computed(() => keys.scoreTypes(props.eventSlug)),
  queryFn: () => fetchScoreTypes(client, props.eventSlug),
  select: (set) => set.scoreTypes,
  enabled: mayOrganise,
  retry: false,
});

const queue = computed(() => flags.value ?? []);

/** Each flag's corrected scores as entered, or null while any input is empty. */
const corrections = ref<Record<number, Scores | null>>({});

const working = ref<number | null>(null);
const problem = ref<string | null>(null);

/**
 * Put the score right and close the flag together.
 *
 * The API keeps the two apart on purpose — a flag can be cleared without a
 * change — but an Organiser who has just decided the score should not have to
 * remember a second step, and a corrected result left flagged reads to
 * everyone else as a dispute still open.
 */
async function correct(flag: ResultFlag): Promise<void> {
  const scores = corrections.value[flag.id];

  if (scores === null || scores === undefined) {
    return;
  }

  working.value = flag.id;
  problem.value = null;

  try {
    await correctGameResult(client, props.eventSlug, flag.game_id, scores);
    await close(flag);
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'That could not be saved.';
  } finally {
    working.value = null;
  }
}

/** Close a flag whose result turned out to be right after all. */
async function dismiss(flag: ResultFlag): Promise<void> {
  working.value = flag.id;
  problem.value = null;

  try {
    await close(flag);
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'That could not be saved.';
  } finally {
    working.value = null;
  }
}

/**
 * Standings are computed from the Games, so they go stale with the score.
 */
async function close(flag: ResultFlag): Promise<void> {
  await resolveFlag(client, props.eventSlug, flag.game_id);

  await queryClient.invalidateQueries({ queryKey: keys.flags(props.eventSlug) });
  await queryClient.invalidateQueries({ queryKey: keys.standings(props.eventSlug) });
  await queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug) });
}

function title(flag: ResultFlag): string {
  const round = flag.game?.round;

  if (round === undefined) {
    return 'Game';
  }

  return round.name ?? `Round ${round.number}`;
}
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
      <RouterLink
        :to="{ name: 'organise', params: { eventSlug: props.eventSlug } }"
        data-testid="back-to-organise"
        class="inline-flex items-center gap-x-1 self-start text-sm font-medium text-muted-foreground-1 hover:text-foreground focus:text-foreground focus:outline-hidden"
      >
        <ChevronLeft
          class="size-4 shrink-0"
        />
        Back to running the event
      </RouterLink>

      <header>
        <h1 class="text-2xl font-bold tracking-tight text-foreground">
          Disputed results
        </h1>
      </header>

      <AppAlert
        v-if="queue.length === 0"
        data-testid="no-flags"
      >
        Nothing is disputed. Flagged results turn up here.
      </AppAlert>

      <!-- Without the columns there is nothing to enter a correction in, and a
           button that never enables says nothing about why. Closing a flag
           needs no scores, so that stays open. -->
      <AppAlert
        v-if="queue.length > 0 && scoreTypesFailed"
        data-testid="score-types-error"
        tone="error"
      >
        The score columns could not be loaded, so corrections cannot be entered. Reload to try again.
      </AppAlert>

      <section
        v-for="queued in queue"
        :key="queued.id"
        :data-testid="`flag-${queued.id}`"
        class="flex flex-col gap-3 rounded-xl border border-card-line bg-card p-5 shadow-2xs"
      >
        <h2 class="text-xs font-medium uppercase tracking-widest text-muted-foreground">
          {{ title(queued) }} · Table {{ queued.game?.table_number }}
        </h2>

        <p
          v-if="queued.reason"
          class="text-sm text-foreground"
        >
          “{{ queued.reason }}”
        </p>
        <p class="text-sm text-muted-foreground-1">
          Flagged by {{ queued.flagged_by.name }}
        </p>

        <template v-if="mayChange">
          <!-- Seeded from the stored scores: a correction is usually one number
               out of several, and retyping the rest invites a new mistake. -->
          <ResultScoreInputs
            v-if="scoreTypes && queued.game"
            v-model="corrections[queued.id]"
            :score-types="scoreTypes"
            :attendees="queued.game.attendees"
            seeded
          />

          <AppButton
            :data-testid="`correct-flag-${queued.id}`"
            :disabled="working === queued.id || !corrections[queued.id]"
            block
            @click="correct(queued)"
          >
            {{ working === queued.id ? 'Saving…' : 'Correct and resolve' }}
          </AppButton>

          <!-- A flag can be right about there being a dispute and wrong about
               the score, so clearing one is not the same as changing it. -->
          <AppButton
            :data-testid="`dismiss-flag-${queued.id}`"
            variant="secondary"
            :disabled="working === queued.id"
            block
            @click="dismiss(queued)"
          >
            The result was right
          </AppButton>
        </template>
      </section>

      <AppAlert
        v-if="problem"
        data-testid="flags-problem"
        tone="error"
      >
        {{ problem }}
      </AppAlert>
    </template>
  </main>
</template>
