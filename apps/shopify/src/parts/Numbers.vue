<script setup lang="ts">
import { computed } from 'vue'
import type { Summary } from '../api'
import { age, number, say, t } from '../i18n'

const props = defineProps<{ summary: Summary }>()
const boxes = computed(() => {
  const n = props.summary.numbers
  return [
    { label: t('ordersToday'), value: n.cod_orders, note: t('cod') },
    { label: t('confirmed'), value: n.confirmed, note: t('withoutPerson', { n: number(n.confirmed_without_agent) }), tone: n.confirmed ? 'stat-good' : '' },
    { label: t('needsCall'), value: n.needs_call, note: n.oldest_needs_call_at ? t('oldest', { time: age(n.oldest_needs_call_at) }) : t('noneWaiting'), tone: n.needs_call ? 'stat-bad' : '' },
    { label: t('cancelledBefore'), value: n.cancelled_before_shipping, note: say(n.cancelled_amount.text) },
  ]
})
</script>

<template>
  <s-query-container>
    <s-grid paddingBlockEnd="base" gridTemplateColumns="@container (inline-size > 560px) 1fr 1fr 1fr 1fr, 1fr 1fr" gap="small-200">
      <s-section v-for="box in boxes" :key="box.label" :accessibilityLabel="box.label">
        <s-stack gap="none">
          <s-text color="subdued">{{ box.label }}</s-text>
          <span class="stat-value" :class="box.tone">{{ number(box.value) }}</span>
          <s-text color="subdued">{{ box.note }}</s-text>
        </s-stack>
      </s-section>
    </s-grid>
  </s-query-container>
</template>
