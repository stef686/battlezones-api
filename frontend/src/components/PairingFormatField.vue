<script setup lang="ts">
/**
 * How an Event's Rounds are paired, as the Format screen offers it.
 *
 * Editable until the first Round is paired (ADR 0002 amendment), then shown
 * read-only with the reason. A change can cost settings the new format cannot
 * hold; the API clears them, and this says which before the Organiser saves.
 */
import { useId } from 'vue';

import type { PairingFormat } from '@/api/events';
import { pairingFormatLabel, PAIRING_FORMATS } from '@/lib/event-fields';

defineProps<{
  /** Why the format can no longer change, or null while it can. */
  fixedReason: string | null;
  /** What saving this choice would clear. */
  clears: string[];
  errors?: string[];
}>();

const model = defineModel<PairingFormat>({ required: true });

const name = useId();
</script>

<template>
  <div
    v-if="fixedReason"
    data-testid="format-pairing-format-fixed"
  >
    <p class="block text-sm font-medium text-foreground">
      Pairing format
    </p>
    <p class="mt-1 text-sm text-foreground">
      {{ pairingFormatLabel(model) }}
    </p>
    <p class="mt-1 text-sm text-muted-foreground-1">
      {{ fixedReason }}
    </p>
  </div>

  <fieldset v-else>
    <legend class="mb-2 block text-sm font-medium text-foreground">
      Pairing format
    </legend>

    <div class="flex flex-col gap-2">
      <label
        v-for="format in PAIRING_FORMATS"
        :key="format.value"
        class="flex items-center gap-3 rounded-lg border border-card-line bg-card px-4 py-3 text-sm"
        :class="format.available ? 'cursor-pointer text-foreground' : 'cursor-not-allowed text-muted-foreground'"
      >
        <input
          v-model="model"
          type="radio"
          :name="name"
          :value="format.value"
          :disabled="!format.available"
          :data-testid="`format-pairing-format-${format.value}`"
          class="size-4 shrink-0 border-border bg-background-2 text-primary focus:ring-primary disabled:opacity-50"
        >
        <span class="flex-1">{{ format.label }}</span>
        <span
          v-if="!format.available"
          class="text-xs text-muted-foreground"
        >
          Coming soon
        </span>
      </label>
    </div>

    <ul
      v-if="clears.length > 0"
      data-testid="format-pairing-format-clears"
      class="mt-2 flex flex-col gap-1 text-sm text-muted-foreground-1"
    >
      <li
        v-for="line in clears"
        :key="line"
      >
        {{ line }}
      </li>
    </ul>

    <p
      v-for="message in errors"
      :key="message"
      class="mt-2 text-sm text-destructive"
    >
      {{ message }}
    </p>
  </fieldset>
</template>
