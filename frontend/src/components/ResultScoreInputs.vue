<script setup lang="ts">
import { computed, reactive, watch } from 'vue';

import type { Scores } from '@/api/results';
import { submittedColumns, type ScoreColumn } from '@/api/rounds';

/**
 * The inputs a Result is entered in: one per submitted Score Type, for every
 * team in the Game.
 *
 * A Result is whole or absent, so this hands its form a payload only once
 * every input holds a number, and `null` until then. Derived Score Types are
 * never offered: they are worked out from the rest, and the API refuses them.
 */
const props = withDefaults(defineProps<{
  scoreTypes: Pick<ScoreColumn, 'slug' | 'name' | 'abbreviation' | 'is_derived'>[];
  attendees: { id: number; name: string; scores?: Record<string, number | string> }[];
  /**
   * Start from the stored scores rather than blank. A correction is usually
   * one number out of several, and retyping the rest invites a new mistake
   * into a screen that exists to fix one.
   */
  seeded?: boolean;
}>(), { seeded: false });

/** The payload to send, or null while any input is still empty. */
const model = defineModel<Scores | null>({ default: null });

const columns = computed(() => submittedColumns(props.scoreTypes));

/** A column of numbers has no room for "Secondary Objectives" beside another. */
const abbreviated = computed(() => columns.value.length > 1);

/** What each input holds: a number once typed, '' while empty. */
const entries = reactive<Record<number, Record<string, number | string>>>({});

function seed(): void {
  for (const attendee of props.attendees) {
    const stored = attendee.scores ?? {};

    entries[attendee.id] = Object.fromEntries(columns.value.map((column) => {
      const value = stored[column.slug];

      return [column.slug, props.seeded && value !== undefined ? Number(value) : ''];
    }));
  }
}

/**
 * Reseeded only when the Game's shape changes, so a refetch of the same Game
 * does not wipe what is being typed.
 */
const shape = computed(() => [
  props.attendees.map((attendee) => attendee.id).join(','),
  columns.value.map((column) => column.slug).join(','),
].join('|'));

watch(shape, seed, { immediate: true });

function isNumber(value: number | string | undefined): value is number {
  return typeof value === 'number' && Number.isFinite(value);
}

/**
 * Null while any input is empty, and for an Event with nothing a Player
 * enters: a payload of empty rows is one the API refuses.
 */
const scores = computed<Scores | null>(() => {
  if (columns.value.length === 0) {
    return null;
  }

  const payload: Scores = {};

  for (const attendee of props.attendees) {
    payload[attendee.id] = {};

    for (const column of columns.value) {
      const value = entries[attendee.id]?.[column.slug];

      if (!isNumber(value)) {
        return null;
      }

      payload[attendee.id]![column.slug] = value;
    }
  }

  return payload;
});

watch(scores, (next) => {
  model.value = next;
}, { immediate: true });
</script>

<template>
  <div
    class="grid items-center gap-x-3 gap-y-2"
    :style="{ gridTemplateColumns: `minmax(0, 1fr) repeat(${columns.length}, 5.5rem)` }"
  >
    <span aria-hidden="true" />
    <span
      v-for="column in columns"
      :key="column.slug"
      :data-testid="`score-heading-${column.slug}`"
      class="truncate text-right text-xs font-medium uppercase tracking-widest text-muted-foreground"
    >
      <template v-if="abbreviated">
        <span aria-hidden="true">{{ column.abbreviation }}</span>
        <span class="sr-only">{{ column.name }}</span>
      </template>
      <template v-else>{{ column.name }}</template>
    </span>

    <template
      v-for="attendee in attendees"
      :key="attendee.id"
    >
      <span class="min-w-0 truncate text-sm text-foreground">{{ attendee.name }}</span>
      <!-- Each input is named for both its column and its team: a heading
           above it and a name beside it are not a label to a screen reader. -->
      <input
        v-for="column in columns"
        :key="column.slug"
        v-model="entries[attendee.id]![column.slug]"
        type="number"
        inputmode="decimal"
        step="0.01"
        required
        :aria-label="`${column.name}, ${attendee.name}`"
        :data-testid="`score-input-${attendee.id}-${column.slug}`"
        class="w-full rounded-lg border border-border bg-background-2 px-3 py-2 text-right text-lg tabular-nums text-foreground focus:border-primary focus:ring-1 focus:ring-primary focus:outline-hidden"
      >
    </template>
  </div>
</template>
