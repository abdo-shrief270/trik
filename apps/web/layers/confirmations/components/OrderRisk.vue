<script setup lang="ts">
import { riskBands, riskLevel } from '../../inbox/utils/inbox'

/**
 * An order's refusal risk: the score out of 100, whether it passed the seller's limit, and why. `all` lists every
 * reason (the order page), otherwise the three biggest. Hidden until scored, and where risk is not on.
 */
const props = withDefaults(defineProps<{ orderId: string; refreshKey?: number; level?: 2 | 3; all?: boolean }>(), { refreshKey: 0, level: 3, all: false })
const { t, locale } = useI18n()
const { can } = usePermissions()

const { data } = useAsyncData(
  () => `order-risk:${props.orderId}:${props.refreshKey ?? 0}`,
  async () => {
    try {
      return (await call(useApi().GET('/orders/{order}/risk', { params: { ...inWorkspace(), path: { order: props.orderId } } }))).data ?? null
    } catch {
      return null // not scored yet, or risk isn't on for this workspace
    }
  },
  { watch: [() => props.orderId, () => props.refreshKey] },
)

const band = computed(() => (data.value ? riskLevel(data.value.score, riskBands(data.value.threshold)) : 'low'))
const reasons = computed(() => (props.all ? data.value?.reasons ?? [] : data.value?.top ?? []).filter((r) => r.points !== 0))
const text = (r: { text: { ar: string; en: string } }) => (locale.value === 'ar' ? r.text.ar : r.text.en)
</script>

<template>
  <section v-if="data" :aria-label="t('orderRisk.title')">
    <div class="flex items-center justify-between gap-3">
      <component :is="level === 2 ? 'h2' : 'h3'" class="flex items-center gap-1" :class="level === 2 ? 'text-title font-semibold' : 'font-semibold'">{{ t('orderRisk.title') }}<UiHelp :title="t('help.risk.title')" :text="t('help.risk.body')" :href="helpUrl('refusal-risk', locale)" /></component>
      <p class="shrink-0 font-semibold tabular-nums" :class="{ high: 'text-danger', medium: 'text-warning', low: 'text-success' }[band]"><bdi dir="ltr">{{ data.score }} / 100</bdi> <span class="text-caption">· {{ t(`orderRisk.level.${band}`) }}</span></p>
    </div>
    <UiProgress class="mt-2" :value="data.score" :label="t('orderRisk.title')" :value-text="`${data.score} / 100, ${t(`orderRisk.level.${band}`)}`" :tone="band === 'high' ? 'danger' : band === 'medium' ? 'warning' : 'success'" />
    <ul v-if="reasons.length" class="mt-2.5 space-y-1.5 text-caption">
      <li v-for="r in reasons" :key="r.code" class="flex items-start justify-between gap-3">
        <span><bdi>{{ text(r) }}</bdi></span>
        <span class="shrink-0 font-semibold tabular-nums" :class="r.points > 0 ? 'text-danger' : 'text-success'" dir="ltr">{{ r.points > 0 ? '+' : '−' }}{{ Math.abs(r.points) }}</span>
      </li>
    </ul>
    <p class="mt-2 text-caption text-muted">
      {{ data.flagged ? t('orderRisk.flagged', { n: data.threshold }) : t('orderRisk.threshold', { n: data.threshold }) }}
      <NuxtLink v-if="all && can('risk.settings.manage')" to="/settings/risk" class="font-medium text-indigo hover:underline">{{ t('order.page.riskChange') }}</NuxtLink>
    </p>
  </section>
</template>
