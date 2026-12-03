<script setup lang="ts">
import { CANCEL_REASONS, type CancelReasonCode } from '../utils/orders'

/** Why the order is cancelled (#142): optional, but it is what the confirmation report counts. */
const model = defineModel<CancelReasonCode | ''>({ default: '' })
const { t } = useI18n()
const options = computed(() => [{ value: '', label: t('cancelReasons.pick') }, ...CANCEL_REASONS.map((r) => ({ value: r, label: t(`cancelReasons.${r}`) }))])
</script>

<template>
  <UiSelect v-model="model" :label="t('cancelReasons.label')" :options="options" />
</template>
