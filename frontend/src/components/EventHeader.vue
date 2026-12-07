<script setup lang="ts">
/**
 * The header every Event screen opens with.
 *
 * Nothing is drawn until the Event is read: an Event nobody may see answers
 * 404, and a header naming it blank above that screen's own "not found" reads
 * as a bug rather than as an answer.
 *
 * It names the Event once, at the top of all thirteen of its screens, so a
 * Player who deep-linked into Standings knows whose Standings they are. It
 * scrolls away with the page: mid-round the pairings matter more than the
 * name of the Event a Player is already standing in.
 *
 * What it looks like is `EventHeaderSurface`, shared with the create wizard's
 * preview. The safe-area inset is the header's own: the background runs under
 * the status bar, and only the type clears it.
 *
 * A Draft is read only by its Organisers, so the notice that says so needs
 * no viewer check: anyone else never gets this far. A Cancelled Event is read
 * by anyone holding its link, and its notice is for all of them: when it was
 * called off, and why if the Lead said. Either is amber, never the Event
 * Colour, because it is about the Event's state and an Organiser's own colour
 * could make it vanish into the header.
 */
import { useQuery } from '@tanstack/vue-query';
import { computed } from 'vue';

import { useApiClient } from '@/api';
import { fetchEvent } from '@/api/events';
import { keys } from '@/api/keys';
import EventHeaderSurface from '@/components/EventHeaderSurface.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { formatDateRange } from '@/lib/dates';

const props = defineProps<{ eventSlug: string }>();

const client = useApiClient();

const { data: event } = useQuery({
  queryKey: computed(() => keys.event(props.eventSlug)),
  queryFn: () => fetchEvent(client, props.eventSlug),
  retry: false,
});

const statusNotice = computed((): string | null => {
  if (event.value?.status === 'draft') {
    return 'Draft — only Organisers can see this event';
  }

  if (event.value?.status === 'cancelled') {
    // Read on the hall's clock, as every other date of the Event is.
    const on = formatDateRange(event.value.cancelled_at, null, event.value.timezone);

    return on === '' ? 'Cancelled' : `Cancelled on ${on}`;
  }

  return null;
});

const cancellationReason = computed(() => (event.value?.status === 'cancelled' ? event.value.cancellation_reason : null));

const dates = computed(() => formatDateRange(event.value?.starts_at ?? null, event.value?.ends_at ?? null));
</script>

<template>
  <EventHeaderSurface
    v-if="event"
    tag="header"
    inset-top
    data-testid="event-header"
    :name="event.name"
    :game-system="event.game_system?.name ?? null"
    :dates="dates"
    :banner="event.banner"
  >
    <template
      v-if="statusNotice"
      #notice
    >
      <StatusBadge
        as="p"
        data-testid="event-header-visibility"
        class="mb-2 self-start bg-background-2/80"
      >
        {{ statusNotice }}
      </StatusBadge>
      <p
        v-if="cancellationReason"
        data-testid="event-header-cancellation-reason"
        class="mb-2 max-w-prose self-start rounded-md border border-warning/40 bg-background-2/80 px-2.5 py-1 text-xs text-warning"
      >
        {{ cancellationReason }}
      </p>
    </template>
  </EventHeaderSurface>
</template>
