<script setup lang="ts">
import { computed } from 'vue'
import type { Summary } from '../api'
import { clock, duration, number, orders, t } from '../i18n'
import Connection from '../parts/Connection.vue'

/** XX1: the number is disconnected. What happened, what happens to the orders meanwhile, and one button. */
const props = defineProps<{ summary: Summary }>()
defineEmits<{ changed: [] }>()

const waiting = computed(() => props.summary.connection.waiting_orders)
const what = computed(() => {
  const at = props.summary.connection.whatsapp.disconnected_at
  const when = at ? clock(at, props.summary.timezone, props.summary.date) : null
  const happened = when ? t(when.today ? 'brokenAt' : 'brokenOn', { time: when.text }) : t('brokenNow')
  const n = waiting.value
  return n === 0 ? happened : `${happened} ${n === 1 ? t('orderWaits') : n === 2 ? t('twoWait') : t('ordersWait', { n: orders(n) })}`
})
const see = computed(() => (waiting.value === 1 ? t('seeOrder') : waiting.value === 2 ? t('seeTwo') : t('seeOrders', { n: orders(waiting.value) || number(waiting.value) })))
</script>

<template>
  <s-page heading="Trik">
    <s-banner :heading="t('broken')" tone="critical">
      {{ what }}
      <s-button slot="secondary-actions" variant="secondary" :href="summary.links.whatsapp" target="_blank">{{ t('connectAgain') }}</s-button>
    </s-banner>
    <Connection :summary="summary" @changed="$emit('changed')" />
    <s-section slot="aside" :heading="t('meanwhile')">
      <s-paragraph>{{ t('meanwhileText', { time: duration(summary.connection.needs_call_after) }) }}</s-paragraph>
      <s-link v-if="waiting" :href="summary.links.waiting" target="_blank">{{ see }}</s-link>
    </s-section>
  </s-page>
</template>
