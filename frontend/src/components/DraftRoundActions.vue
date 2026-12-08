<script setup lang="ts">
/**
 * What an Organiser does with a Draft Round, under its header on the Round
 * screen: read what it holds, then publish it.
 *
 * It lives on the screen Players see rather than on one of its own, so what
 * an Organiser publishes is exactly what they reviewed.
 *
 * Publishing tells every Player in the Round, so it is asked first even
 * though it can be undone. The Organiser stays where they are afterwards; the
 * Round, the list of Rounds and the Event are all read again, because
 * publishing the first Round may be what starts the Event.
 */
import { useQueryClient } from '@tanstack/vue-query';
import { computed, ref } from 'vue';

import { useApiClient } from '@/api';
import { ApiError } from '@/api/errors';
import { keys } from '@/api/keys';
import { publishRound, roundTitle, type RoundDetail } from '@/api/rounds';
import AppAlert from '@/components/AppAlert.vue';
import AppButton from '@/components/AppButton.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';

const props = defineProps<{
  eventSlug: string;
  round: RoundDetail;
}>();

const client = useApiClient();
const queryClient = useQueryClient();

const confirming = ref(false);
const publishing = ref(false);
const problem = ref<string | null>(null);

const title = computed(() => roundTitle(props.round));

/**
 * "12 games · 1 bye · 2 rematches". Rematches only where there are some: the
 * API flags them only in a format where meeting again is a problem, and a
 * "0 rematches" there would read as a check that was never made elsewhere.
 */
const summary = computed(() => {
  const games = props.round.games.filter((game) => !game.is_bye).length;
  const byes = props.round.games.length - games;
  const rematches = props.round.games.filter((game) => game.is_rematch === true).length;

  const parts = [counted(games, 'game'), counted(byes, 'bye')];

  if (rematches > 0) {
    parts.push(counted(rematches, 'rematch', 'rematches'));
  }

  return parts.join(' · ');
});

function counted(count: number, one: string, many = `${one}s`): string {
  return `${count} ${count === 1 ? one : many}`;
}

async function publish(): Promise<void> {
  publishing.value = true;
  problem.value = null;

  try {
    const published = await publishRound(client, props.eventSlug, props.round.id);

    queryClient.setQueryData(keys.round(props.eventSlug, props.round.id), published);
    await Promise.all([
      // Exact: the publish answered with this Round, and no other changed.
      queryClient.invalidateQueries({ queryKey: keys.rounds(props.eventSlug), exact: true }),
      queryClient.invalidateQueries({ queryKey: keys.event(props.eventSlug), exact: true }),
      // An Organiser who also plays now has a Game to be told about. The
      // pulse needs no nudge: it starts once the Event reads as active.
      queryClient.invalidateQueries({ queryKey: keys.myGame(props.eventSlug) }),
    ]);
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'The round could not be published.';
  } finally {
    publishing.value = false;
  }
}
</script>

<template>
  <section
    data-testid="draft-actions"
    aria-label="Publish this round"
    class="flex flex-col gap-3"
  >
    <p
      data-testid="draft-summary"
      class="text-center text-sm text-muted-foreground-1"
    >
      {{ summary }}
    </p>

    <!-- Full width and thumb height: an Organiser publishes standing in a
         hall with a phone in one hand. -->
    <AppButton
      data-testid="publish-round"
      :disabled="publishing"
      block
      @click="confirming = true"
    >
      {{ publishing ? 'Publishing…' : `Publish ${title}` }}
    </AppButton>

    <AppAlert
      v-if="problem !== null"
      data-testid="draft-actions-problem"
      tone="error"
    >
      {{ problem }}
    </AppAlert>

    <ConfirmDialog
      v-model:open="confirming"
      :title="`Publish ${title}?`"
      confirm-label="Publish"
      confirm-variant="primary"
      testid="publish-round-confirm"
      @confirm="publish"
    >
      Players see their pairings and are told now.
    </ConfirmDialog>
  </section>
</template>
