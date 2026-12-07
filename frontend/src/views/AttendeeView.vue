<script setup lang="ts">
import { ChevronLeft, Pencil } from 'lucide-vue-next';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';

import { useApiClient } from '@/api';
import { revealArmyLists, unlockArmyList } from '@/api/army-lists';
import { ApiError } from '@/api/errors';
import { fetchAttendee, fetchEvent, organiserMayChange } from '@/api/events';
import { keys } from '@/api/keys';
import AllegianceBadge from '@/components/AllegianceBadge.vue';
import AppButton from '@/components/AppButton.vue';
import MissingNotice from '@/components/MissingNotice.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import TabStrip from '@/components/TabStrip.vue';
import AppAvatar from '@/components/AppAvatar.vue';

const props = defineProps<{ eventSlug: string; attendeeId: string }>();

const client = useApiClient();
const queryClient = useQueryClient();

const { data: event } = useQuery({
  queryKey: computed(() => keys.event(props.eventSlug)),
  queryFn: () => fetchEvent(client, props.eventSlug),
  retry: false,
});

/** Every Organiser control here writes, so none is offered on a Cancelled Event. */
const mayChange = computed(() => organiserMayChange(event.value));

const { data: attendee, isPending, error } = useQuery({
  queryKey: computed(() => keys.attendee(props.eventSlug, Number(props.attendeeId))),
  queryFn: () => fetchAttendee(client, props.eventSlug, Number(props.attendeeId)),
  retry: false,
});

// A team in an Event nobody may see, a team that never existed, and a team in
// another Event all answer the same way here.
const missing = computed(() => error.value instanceof ApiError && error.value.kind === 'not_found');

/**
 * Whether this reader is entitled to the lists at all.
 *
 * The API omits `army_list` rather than nulling it when a team's lists are
 * closed, so an absent key and an empty list mean different things: one is
 * not yet the reader's business, the other is what the Player submitted.
 */
const listsRevealed = computed(() => (attendee.value?.members ?? [])
  .some((member) => member.army_list !== undefined));

/**
 * The Player whose list is open.
 *
 * Tabbed rather than stacked, exactly as a Game's two sides are: a list runs
 * to a screenful, and a reader who came to see what one half of a doubles
 * team brought should not scroll past the other half to reach it.
 */
const openPlayer = ref(0);

watch(() => props.attendeeId, () => {
  openPlayer.value = 0;
});

const working = ref(false);
const problem = ref<string | null>(null);

/** Free a team whose lists are held up by a Player who never submitted. */
async function reveal(): Promise<void> {
  await run(() => revealArmyLists(client, props.eventSlug, Number(props.attendeeId)));
}

/** Reopen one Player's list, which is the only way back out of locked. */
async function unlock(memberId: number): Promise<void> {
  await run(() => unlockArmyList(client, props.eventSlug, Number(props.attendeeId), memberId));
}

async function run(action: () => Promise<unknown>): Promise<void> {
  working.value = true;
  problem.value = null;

  try {
    await action();
    await queryClient.invalidateQueries({ queryKey: keys.attendee(props.eventSlug, Number(props.attendeeId)) });
  } catch (caught) {
    problem.value = caught instanceof ApiError ? caught.message : 'That could not be done.';
  } finally {
    working.value = false;
  }
}
</script>

<template>
  <main class="mx-auto flex w-full max-w-md flex-col gap-6 p-5">
    <!-- The Attendees tab reaches this list too, but it is no longer the only
         way in: the standings now open a team from its row, and a reader who
         arrived that way has no way back to the list they were reading
         without one. -->
    <RouterLink
      :to="{ name: 'attendees', params: { eventSlug: props.eventSlug } }"
      data-testid="back-to-attendees"
      class="inline-flex items-center gap-x-1 self-start text-sm font-medium text-muted-foreground-1 hover:text-foreground focus:text-foreground focus:outline-hidden"
    >
      <ChevronLeft class="size-4 shrink-0" />
      Back to the attendees
    </RouterLink>

    <p
      v-if="isPending"
      class="text-muted-foreground-1"
    >
      Loading the team…
    </p>

    <MissingNotice
      v-else-if="missing"
      thing="team"
    />

    <p
      v-else-if="error"
      data-testid="attendee-error"
      role="alert"
      class="text-destructive"
    >
      {{ (error as ApiError).message }}
    </p>

    <template v-else-if="attendee">
      <!-- Badge on the left with the name and allegiance beside it, so the
           three read as one identity rather than as a picture with a heading
           under it. Big, because there is room and only one team here: this
           is the page that answers "is this them?". -->
      <header class="flex items-center gap-4">
        <AppAvatar
          :name="attendee.name ?? ''"
          :src="attendee.avatar"
          size="lg"
        />

        <div class="flex min-w-0 flex-col items-start gap-2">
          <h1
            data-testid="attendee-name"
            class="text-2xl font-bold tracking-tight text-foreground"
          >
            {{ attendee.name }}
          </h1>
          <AllegianceBadge :allegiance="attendee.allegiance" />
          <!-- Said to everyone, not only the Organisers: an opponent
               looking the team up should know it has left. -->
          <StatusBadge
            v-if="attendee.dropped_at"
            data-testid="attendee-dropped"
          >
            Dropped
          </StatusBadge>
        </div>

        <!-- Offered on the permission the API sent: a reader who does not
             run the Event is not sent the way in. -->
        <AppButton
          v-if="mayChange"
          :to="{ name: 'attendee-edit', params: { eventSlug: props.eventSlug, attendeeId: props.attendeeId } }"
          data-testid="edit-attendee"
          variant="ghost"
          size="sm"
          class="ms-auto shrink-0 self-start"
        >
          <Pencil class="size-4 shrink-0" />
          <span class="sr-only">Edit attendee</span>
        </AppButton>
      </header>

      <section class="flex flex-col gap-3">
        <h2 class="sr-only">
          {{ attendee.members.length === 1 ? 'Player' : 'Players' }}
        </h2>

        <!-- The Players are the tabs, so the panel does not name the one it
             is showing: the lit tab above it already does. -->
        <TabStrip
          v-model="openPlayer"
          :items="attendee.members"
          label="Players"
          id-prefix="player"
        >
          <template #default="{ item: member }">
            <article
              :data-testid="`member-${member.id}`"
              class="flex flex-col gap-0.5 rounded-xl border border-card-line bg-card px-4 py-3.5 shadow-2xs"
            >
              <p
                data-testid="member-faction"
                class="text-sm"
                :class="member.faction ? 'text-muted-foreground-1' : 'text-muted-foreground'"
              >
                {{ member.faction?.name ?? 'Faction not chosen' }}
              </p>

              <p
                v-if="!listsRevealed"
                class="text-sm"
                :class="member.army_list_locked ? 'text-success' : 'text-muted-foreground'"
              >
                {{ member.army_list_locked ? 'List in' : 'List not submitted' }}
              </p>

              <p
                v-else
                :data-testid="`army-list-${member.id}`"
                class="mt-2 whitespace-pre-wrap text-sm"
                :class="member.army_list ? 'text-foreground' : 'text-muted-foreground'"
              >
                {{ member.army_list || 'No list was written.' }}
              </p>

              <!-- Locking has no other way out, and a wrong list matters to
                   every opponent who prepares against it. -->
              <AppButton
                v-if="mayChange && member.army_list_locked"
                :data-testid="`unlock-${member.id}`"
                variant="secondary"
                size="sm"
                :disabled="working"
                class="mt-2 self-start"
                @click="unlock(member.id)"
              >
                Reopen this list
              </AppButton>
            </article>
          </template>
        </TabStrip>

        <!-- Closed lists are said to be closed. A blank where a list would be
             reads as a Player who never wrote one. -->
        <p
          v-if="!listsRevealed"
          data-testid="lists-not-revealed"
          class="text-sm text-muted-foreground"
        >
          Army lists have not been revealed. They open once every player on the team has submitted.
        </p>

        <AppButton
          v-if="mayChange && !listsRevealed"
          data-testid="reveal-army-lists"
          variant="secondary"
          size="sm"
          :disabled="working"
          class="self-start"
          @click="reveal"
        >
          Reveal these lists anyway
        </AppButton>

        <p
          v-if="problem"
          data-testid="attendee-problem"
          role="alert"
          class="text-sm text-destructive"
        >
          {{ problem }}
        </p>
      </section>
    </template>
  </main>
</template>
