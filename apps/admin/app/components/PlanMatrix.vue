<script setup lang="ts">
/**
 * The plan matrix (H23): plans across, features and the plans' limits down. A tick puts the feature in the plan; what
 * differs from what is saved is marked. A table from `md`; on a phone one plan at a time, with switches.
 */
export interface MatrixPlan { key: string; workspaces: number; limits: Record<LimitName, number> | null }
export type LimitName = 'included_orders' | 'seats' | 'numbers' | 'daily_broadcast_limit'
const props = defineProps<{ plans: MatrixPlan[]; rows: { feature: string; plans: string[]; needs?: string[] }[]; ticks: Record<string, string[]>; limits: Record<string, Record<LimitName, string>>; invalid: string[]; mayChange: boolean }>()
const emit = defineEmits<{ tick: [feature: string, plan: string, on: boolean]; limit: [plan: string, name: LimitName, value: string] }>()
const LIMITS = ['included_orders', 'seats', 'numbers', 'daily_broadcast_limit'] as const
const { t } = useI18n()
const w = useFeatureWords()
const wide = useMediaQuery(FRAME_QUERY.tablet)
const groups = computed(() => groupByArea(props.rows))
const has = (feature: string, plan: string) => (props.ticks[feature] ?? []).includes(plan)
const had = (feature: string, plan: string) => (props.rows.find((r) => r.feature === feature)?.plans ?? []).includes(plan)
const limitChanged = (p: MatrixPlan, n: LimitName) => !!p.limits && props.limits[p.key]?.[n] !== String(p.limits[n])
const bad = (p: string, n: string) => props.invalid.includes(`${p}.${n}`)
const one = ref(props.plans.find((p) => p.limits)?.key ?? props.plans[0]?.key ?? '')
const current = computed(() => props.plans.find((p) => p.key === one.value) ?? props.plans[0]!)
const changesOn = (p: MatrixPlan) => props.rows.filter((r) => has(r.feature, p.key) !== had(r.feature, p.key)).length + LIMITS.filter((n) => limitChanged(p, n)).length
const planTabs = computed(() => props.plans.map((p) => ({ value: p.key, label: `${w.plan(p.key)}${changesOn(p) ? ' •' : ''}` })))
</script>

<template>
  <div v-if="wide" class="overflow-x-auto rounded-card border border-line">
    <table class="w-full border-collapse">
      <caption class="sr-only">{{ t('pf.title') }}</caption>
      <thead>
        <tr class="border-b border-line bg-surface-page text-caption text-muted">
          <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('ff.cols.feature') }}</th>
          <th v-for="p in plans" :key="p.key" scope="col" class="px-3 py-2 text-start font-medium"><span class="block text-ink">{{ w.plan(p.key) }}</span>{{ t('ff.countWorkspaces', { n: w.num(p.workspaces) }) }}</th>
        </tr>
      </thead>
      <tbody>
        <tr class="border-b border-line"><th scope="rowgroup" :colspan="plans.length + 1" class="px-4 pt-3 pb-2 text-start font-semibold">{{ t('pf.limits') }} <span class="text-caption font-normal text-muted">{{ t('pf.limitsSub') }}</span></th></tr>
        <tr v-for="n in LIMITS" :key="n" class="border-b border-line-soft">
          <th scope="row" class="px-4 py-2 text-start font-medium">{{ t(`pf.limit.${n}`) }}<span class="block text-caption font-normal text-muted">{{ t(`pf.limitHint.${n}`) }}</span></th>
          <td v-for="p in plans" :key="p.key" class="px-3 py-2 align-top">
            <div v-if="p.limits" class="w-24">
              <UiInput :model-value="limits[p.key]?.[n]" :label="t('pf.limitOf', { limit: t(`pf.limit.${n}`), plan: w.plan(p.key) })" hide-label inputmode="numeric" dir="ltr" :disabled="!mayChange" :error="bad(p.key, n) ? t('pf.number') : undefined" @update:model-value="(v) => emit('limit', p.key, n, v ?? '')" />
              <UiChip v-if="limitChanged(p, n)" tone="warn" class="mt-1">{{ t('pf.was', { n: w.num(p.limits[n]) }) }}</UiChip>
            </div>
            <span v-else class="text-muted">–</span>
          </td>
        </tr>
      </tbody>
      <tbody v-for="g in groups" :key="g.id">
        <tr class="border-b border-line"><th scope="rowgroup" :colspan="plans.length + 1" class="px-4 pt-3 pb-2 text-start font-semibold">{{ t(`ff.areas.${g.id}`) }}</th></tr>
        <tr v-for="r in g.rows" :key="r.feature" class="border-b border-line-soft">
          <th scope="row" class="px-4 py-2 text-start font-medium"><NuxtLink :to="`/features/${r.feature}`" class="hover:text-indigo hover:underline">{{ w.name(r.feature) }}</NuxtLink><span class="flex flex-wrap items-center gap-1.5 text-caption font-normal text-muted"><HqCode :value="r.feature" /><template v-if="r.needs?.length">· {{ t('pf.needs', { list: r.needs.map(w.name).join(t('states.listSep')) }) }}</template></span></th>
          <td v-for="p in plans" :key="p.key" class="px-3 py-2">
            <UiCheckbox :model-value="has(r.feature, p.key)" :label="t('pf.in', { feature: w.name(r.feature), plan: w.plan(p.key) })" hide-label :disabled="!mayChange" @update:model-value="(on: boolean) => emit('tick', r.feature, p.key, on)" />
            <UiChip v-if="has(r.feature, p.key) !== had(r.feature, p.key)" tone="warn" class="mt-1">{{ t(has(r.feature, p.key) ? 'pf.added' : 'pf.removed') }}</UiChip>
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <div v-else>
    <UiSegmented v-model="one" :label="t('ff.plan')" :options="planTabs" block />
    <p class="mt-2 text-caption text-muted">{{ w.plan(current.key) }} · {{ t('ff.countWorkspaces', { n: w.num(current.workspaces) }) }}</p>
    <template v-if="current.limits">
      <h2 class="mt-4 text-caption font-semibold text-muted">{{ t('pf.limits') }}</h2>
      <ul class="divide-y divide-line-soft">
        <li v-for="n in LIMITS" :key="n" class="flex items-center justify-between gap-3 py-2.5">
          <span class="min-w-0"><span class="block font-medium">{{ t(`pf.limit.${n}`) }}</span><span class="block text-caption text-muted">{{ t(`pf.limitHint.${n}`) }}</span><UiChip v-if="limitChanged(current, n)" tone="warn">{{ t('pf.was', { n: w.num(current.limits[n]) }) }}</UiChip></span>
          <div class="w-24 shrink-0"><UiInput :model-value="limits[current.key]?.[n]" :label="t(`pf.limit.${n}`)" hide-label inputmode="numeric" dir="ltr" :disabled="!mayChange" :error="bad(current.key, n) ? t('pf.number') : undefined" @update:model-value="(v) => emit('limit', current.key, n, v ?? '')" /></div>
        </li>
      </ul>
    </template>
    <template v-for="g in groups" :key="g.id">
      <h2 class="mt-4 text-caption font-semibold text-muted">{{ t(`ff.areas.${g.id}`) }}</h2>
      <ul class="divide-y divide-line-soft">
        <li v-for="r in g.rows" :key="r.feature" class="flex items-center justify-between gap-3 py-2.5">
          <span class="min-w-0"><span class="block font-medium">{{ w.name(r.feature) }}</span><span class="block text-caption text-muted">{{ r.needs?.length ? t('pf.needs', { list: r.needs.map(w.name).join(t('states.listSep')) }) : r.feature }}</span><UiChip v-if="has(r.feature, current.key) !== had(r.feature, current.key)" tone="warn">{{ t(has(r.feature, current.key) ? 'pf.added' : 'pf.removed') }}</UiChip></span>
          <UiSwitch :model-value="has(r.feature, current.key)" :label="t('pf.in', { feature: w.name(r.feature), plan: w.plan(current.key) })" hide-label :disabled="!mayChange" @update:model-value="(on: boolean) => emit('tick', r.feature, current.key, on)" />
        </li>
      </ul>
    </template>
  </div>
</template>
