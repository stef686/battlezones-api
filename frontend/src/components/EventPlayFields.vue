<script setup lang="ts">
/**
 * How an Event is played: how its Rounds are paired, how many there are,
 * whether Players pick a side, and for Random, whether Rematches are avoided.
 *
 * Edits a value its parent owns and never writes to the API. Every pairing
 * format the API has built can be chosen. A format added later but not yet
 * built is shown disabled as coming soon, rather than accepted and paired as
 * Swiss.
 */
import { computed, useId } from 'vue';

import AvoidRematchesField from '@/components/AvoidRematchesField.vue';
import SwitchField from '@/components/SwitchField.vue';
import TextField from '@/components/TextField.vue';
import type { PairingFormat } from '@/api/events';
import { canOpposeAllegiances, derivesRoundCount, PAIRING_FORMATS, type EventPlay, type FieldErrors } from '@/lib/event-fields';

withDefaults(defineProps<{
  errors?: FieldErrors;
}>(), {
  errors: () => ({}),
});

const model = defineModel<EventPlay>({ required: true });

function update<Field extends keyof EventPlay>(field: Field, value: EventPlay[Field]): void {
  model.value = { ...model.value, [field]: value };
}

/**
 * A format that cannot oppose Allegiances turns the switch off as it is
 * chosen, and one that works out its own Rounds clears the count, so the
 * Event is never sent asking for something its format refuses.
 */
function chooseFormat(format: PairingFormat): void {
  model.value = {
    ...model.value,
    pairing_format: format,
    round_count: derivesRoundCount(format) ? '' : model.value.round_count,
    requires_opposed_allegiance: canOpposeAllegiances(format) && model.value.requires_opposed_allegiance,
  };
}

const allegianceAvailable = computed(() => canOpposeAllegiances(model.value.pairing_format));

const allegianceHint = computed(() => {
  if (!allegianceAvailable.value) {
    return 'Not available for a knockout.';
  }

  return model.value.pairing_format === 'round_robin'
    ? 'Every player meets everyone on the other side once. The larger side takes the byes.'
    : 'Each game is played between opposing sides.';
});

/**
 * Empty means something different in a Round Robin, which has an end of its
 * own; a count past that end plays the schedule again.
 */
const roundCountHint = computed(() => (model.value.pairing_format === 'round_robin'
  ? `Leave empty to play everyone${model.value.requires_opposed_allegiance ? ' on the other side' : ''} once. More rounds than that start again from the top.`
  : 'Leave empty to keep adding rounds until you finish.'));

const formatName = useId();
</script>

<template>
  <div class="flex flex-col gap-5">
    <fieldset>
      <legend class="mb-2 block text-sm font-medium text-foreground">
        Pairing format
      </legend>

      <div class="flex flex-col gap-2">
        <label
          v-for="format in PAIRING_FORMATS"
          :key="format.value"
          :data-testid="`event-pairing-format-${format.value}-option`"
          class="flex items-center gap-3 rounded-lg border border-card-line bg-card px-4 py-3 text-sm"
          :class="format.available ? 'cursor-pointer text-foreground' : 'cursor-not-allowed text-muted-foreground'"
        >
          <input
            type="radio"
            :name="formatName"
            :value="format.value"
            :checked="model.pairing_format === format.value"
            :disabled="!format.available"
            :data-testid="`event-pairing-format-${format.value}`"
            class="size-4 shrink-0 border-border bg-background-2 text-primary focus:ring-primary disabled:opacity-50"
            @change="chooseFormat(format.value)"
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

      <p
        v-for="message in errors.pairing_format"
        :key="message"
        class="mt-2 text-sm text-destructive"
        data-testid="event-pairing-format-error"
      >
        {{ message }}
      </p>
    </fieldset>

    <div
      v-if="derivesRoundCount(model.pairing_format)"
      data-testid="event-knockout-rounds"
    >
      <p class="block text-sm font-medium text-foreground">
        Number of rounds
      </p>
      <p class="mt-1 text-sm text-muted-foreground">
        Set by the field: rounds until one is left, so 8 entries play 3 rounds and 9 play 4.
      </p>
    </div>

    <TextField
      v-else
      :model-value="model.round_count"
      label="Number of rounds"
      inputmode="numeric"
      :hint="roundCountHint"
      testid="event-round-count"
      :errors="errors['settings.round_count']"
      @update:model-value="update('round_count', $event)"
    />

    <SwitchField
      :model-value="model.requires_opposed_allegiance"
      label="Players pick a side (Allegiance)"
      :hint="allegianceHint"
      :disabled="!allegianceAvailable"
      testid="event-allegiance"
      @update:model-value="update('requires_opposed_allegiance', $event)"
    />

    <AvoidRematchesField
      v-if="model.pairing_format === 'random'"
      :model-value="model.avoids_rematches"
      testid="event-avoids-rematches"
      :errors="errors['settings.avoids_rematches']"
      @update:model-value="update('avoids_rematches', $event)"
    />
  </div>
</template>
