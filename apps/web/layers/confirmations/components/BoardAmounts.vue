<script setup lang="ts">
import type { BoardFilters } from '../utils/board'

/** The board's smallest and largest order amount, typed in the shop's own currency (off until that is known). */
defineProps<{ known: boolean }>()
const model = defineModel<BoardFilters>({ required: true })
const { t } = useI18n()
</script>

<template>
  <section class="mt-3.5 space-y-2" role="group" :aria-label="t('board.amount')">
    <CurrencyNotice />
    <div class="grid grid-cols-2 gap-2">
      <UiInput v-model="model.minTotal" :label="t('board.minTotal')" inputmode="decimal" dir="ltr" :disabled="!known" />
      <UiInput v-model="model.maxTotal" :label="t('board.maxTotal')" inputmode="decimal" dir="ltr" :disabled="!known" />
    </div>
  </section>
</template>
