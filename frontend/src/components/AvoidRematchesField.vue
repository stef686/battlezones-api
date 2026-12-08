<script setup lang="ts">
/**
 * Whether a Random Event pairs without a Rematch while any pairing avoids
 * one. Shown only for Random by its parents: Swiss avoids Rematches by its
 * nature, and a Round Robin or a Knockout cannot make one. Its wording lives
 * here so the wizard and the Format screen say the same thing.
 *
 * Edits a value its parent owns and never writes to the API.
 */
import { computed } from 'vue';

import SwitchField from '@/components/SwitchField.vue';

defineProps<{
  testid: string;
  errors?: string[];
}>();

const model = defineModel<boolean>({ required: true });

const hint = computed(() => (model.value
  ? 'Nobody meets the same opponent twice while another pairing avoids it.'
  : 'Rounds are paired purely by chance, so players may meet again.'));
</script>

<template>
  <SwitchField
    v-model="model"
    label="Avoid rematches"
    :hint="hint"
    :testid="testid"
    :errors="errors"
  />
</template>
