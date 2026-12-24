<script setup lang="ts">
import { riskBands, riskLevel } from '../../inbox/utils/inbox'
import type { components } from '~/types/api'
import { addressBody, phoneBody, phoneComplete, type AddressForm } from '../utils/orders'

/**
 * "Before you create it" (W7): the refusal risk of the order being typed, with your own weights (POST /risk/estimate).
 * Nothing is stored. Shows only where risk is on, for people who see phones, once there is a phone and an amount.
 */
type Estimate = components['schemas']['RiskReason']
const props = defineProps<{ phone: string; total: number; method: 'cod' | 'prepaid'; address: AddressForm }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const { view } = useFeatures()
const allowed = computed(() => view('risk') === 'on' && can('orders.orders.create') && can('contacts.pii.view'))
const data = ref<{ score: number; threshold: number; flagged: boolean; reasons: Estimate[] } | null>(null)
let timer: ReturnType<typeof setTimeout> | undefined
let turn = 0
const body = computed(() => {
  if (!allowed.value || !phoneComplete(props.phone) || props.total <= 0) return null
  const a = addressBody(props.address)
  return { phone: phoneBody(props.phone), total: props.total, payment_method: props.method, ...(Object.values(a).some((v) => v !== null) ? { address: a } : {}) }
})
watch(() => JSON.stringify(body.value), () => {
  clearTimeout(timer)
  const mine = ++turn
  if (!body.value) return void (data.value = null)
  const ask = body.value
  // the API allows 60 a minute: ask once typing has paused
  timer = setTimeout(async () => {
    try {
      const res = await call(useApi().POST('/risk/estimate', { params: inWorkspace(), body: ask }))
      if (mine === turn) data.value = res.data
    } catch {
      if (mine === turn) data.value = null
    }
  }, 900)
}, { immediate: true })
onBeforeUnmount(() => { clearTimeout(timer); turn++ })
const band = computed(() => (data.value ? riskLevel(data.value.score, riskBands(data.value.threshold)) : 'low'))
const reasons = computed(() => (data.value?.reasons ?? []).filter((r) => r.points !== 0))
</script>

<template>
  <section v-if="data" class="rounded-card border border-line bg-surface p-4" aria-labelledby="estimate">
    <h2 id="estimate" class="flex items-baseline gap-2 text-title font-semibold">{{ t('create.estimate.title') }}<span class="text-caption font-normal text-muted">{{ t('create.estimate.tag') }}</span></h2>
    <p class="mt-2 flex justify-between gap-3"><span class="text-muted">{{ t('orderRisk.title') }}</span><span class="font-semibold" :class="{ high: 'text-danger', medium: 'text-warning', low: 'text-success' }[band]"><bdi dir="ltr">{{ data.score }} / 100</bdi> · {{ t(`orderRisk.level.${band}`) }}</span></p>
    <UiProgress class="mt-1.5" :value="data.score" :label="t('orderRisk.title')" :tone="band === 'high' ? 'danger' : band === 'medium' ? 'warning' : 'success'" />
    <ul class="mt-2.5 space-y-1.5">
      <li v-for="r in reasons" :key="r.code" class="flex justify-between gap-3"><bdi class="text-muted">{{ locale === 'ar' ? r.text.ar : r.text.en }}</bdi><span class="shrink-0 font-medium" :class="r.points > 0 ? 'text-danger' : 'text-success'" dir="ltr">{{ r.points > 0 ? '+' : '−' }}{{ Math.abs(r.points) }}</span></li>
    </ul>
    <p class="mt-2 text-caption text-muted">{{ t(data.flagged ? 'create.estimate.above' : 'create.estimate.below', { n: data.threshold }) }}</p>
  </section>
</template>
