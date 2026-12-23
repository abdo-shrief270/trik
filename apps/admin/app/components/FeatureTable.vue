<script setup lang="ts">
import type { Feature } from '~/utils/features'

/**
 * The features by area (H21): where each stands, how many workspaces have it, what sellers without it see, the next
 * change, and the Running switch, which is the emergency off. A table from `md`; on a phone the areas fold and each
 * feature is one row that opens its page. In its own component, so typing in a filter elsewhere doesn't redraw it.
 */
const props = defineProps<{ rows: Feature[]; current?: string | null; mayChange: boolean; open: boolean }>()
const emit = defineEmits<{ pick: [feature: string]; running: [feature: Feature] }>()
const { t } = useI18n()
const w = useFeatureWords()
const wide = useMediaQuery(FRAME_QUERY.tablet)
const groups = computed(() => groupByArea(props.rows))
const opened = ref<string[]>(['core'])
const isOpen = (id: string) => props.open || opened.value.includes(id)
const toggle = (id: string) => (opened.value = opened.value.includes(id) ? opened.value.filter((x) => x !== id) : [...opened.value, id])
const viewIcon = { hidden: 'eyeOff', locked: 'lock', coming_soon: 'clock' } as const
/** Everyone has it: nobody sees anything else. */
const everybody = (f: Feature) => !f.emergency_at && ((f.state === 'everyone' && f.percent === 100) || (f.state === 'default' && f.config === 'all'))
const areaLine = (rows: Feature[]) => [
  [rows.filter((r) => r.state === 'everyone').length, 'everyone'], [rows.filter((r) => r.state === 'plans').length, 'plans'], [rows.filter((r) => r.state === 'picked').length, 'picked'],
  [rows.filter((r) => r.state === 'off').length, 'off'], [rows.filter((r) => r.state === 'default').length, 'default'], [rows.filter((r) => r.next_change).length, 'scheduled'],
].filter(([n]) => n).map(([n, k]) => t(`ff.areaLine.${k}`, { n: w.num(n as number) })).join(' · ')
function rowClick(e: MouseEvent, key: string) {
  if (!(e.target as HTMLElement).closest('a, button')) emit('pick', key)
}
</script>

<template>
  <table v-if="wide" class="w-full border-collapse">
    <caption class="sr-only">{{ t('ff.title') }}</caption>
    <thead>
      <tr class="border-b border-line bg-surface-page text-caption text-muted">
        <th scope="col" class="py-2 ps-gutter pe-3 text-start font-medium">{{ t('ff.cols.feature') }}</th>
        <th scope="col" class="px-3 py-2 text-start font-medium">{{ t('ff.cols.where') }}</th>
        <th scope="col" class="px-3 py-2 text-end font-medium whitespace-nowrap">{{ t('ff.cols.on') }}</th>
        <th scope="col" class="px-3 py-2 text-start font-medium">{{ t('ff.cols.without') }}</th>
        <th scope="col" class="px-3 py-2 text-start font-medium">{{ t('ff.cols.next') }}</th>
        <th scope="col" class="py-2 ps-3 pe-gutter text-end font-medium">{{ t('ff.cols.running') }}</th>
      </tr>
    </thead>
    <tbody v-for="g in groups" :key="g.id">
      <tr class="border-b border-line"><th scope="rowgroup" colspan="6" class="ps-gutter pt-4 pb-2 text-start font-semibold">{{ t(`ff.areas.${g.id}`) }} <span class="text-caption font-normal text-muted">{{ t('ff.countFeatures', { n: w.num(g.rows.length) }) }}</span></th></tr>
      <tr
        v-for="f in g.rows" :key="f.feature" class="cursor-pointer border-b border-line-soft transition-colors duration-fast" :aria-current="current === f.feature ? 'true' : undefined"
        :class="current === f.feature ? 'bg-surface-selected' : 'hover:bg-surface-hover'" :data-row-key="f.feature" @click="rowClick($event, f.feature)"
      >
        <td class="py-2 ps-gutter pe-3">
          <button type="button" class="relative text-start font-semibold hit-44 hover:text-indigo hover:underline" @click="emit('pick', f.feature)">{{ w.name(f.feature) }}</button>
          <span class="mt-0.5 flex flex-wrap items-center gap-1.5"><HqCode :value="f.feature" /><UiChip v-if="f.stage" :tone="stageTone(f.stage)">{{ w.stage(f.stage) }}</UiChip></span>
        </td>
        <td class="px-3 py-2">
          <UiChip v-if="f.emergency_at" tone="bad" icon="ban">{{ w.where(f) }}</UiChip>
          <template v-else><span class="block">{{ w.where(f) }}</span><span v-for="line in w.whereSub(f)" :key="line" class="block text-caption text-muted">{{ line }}</span></template>
        </td>
        <td class="px-3 py-2 text-end tabular-nums" :class="f.on ? '' : 'text-muted'">{{ w.num(f.on) }}</td>
        <td class="px-3 py-2"><span v-if="everybody(f)" class="text-muted">–</span><span v-else class="inline-flex items-center gap-1.5 whitespace-nowrap"><UiIcon :name="viewIcon[f.seller_view]" :size="14" class="text-muted" />{{ w.view(f.seller_view) }}</span></td>
        <td class="px-3 py-2 whitespace-nowrap"><span v-if="f.next_change" class="inline-flex items-center gap-1.5"><UiIcon name="calendar" :size="14" class="text-muted" />{{ w.nextChange(f) }}<UiChip v-if="f.next_change.held" tone="warn">{{ t('ff.held') }}</UiChip></span><span v-else class="text-muted">–</span></td>
        <td class="py-2 ps-3 pe-gutter">
          <div class="flex justify-end"><UiSwitch :model-value="!f.emergency_at" :label="t('ff.runningOf', { feature: w.name(f.feature) })" hide-label :disabled="!mayChange" @update:model-value="emit('running', f)" /></div>
        </td>
      </tr>
    </tbody>
  </table>

  <div v-else>
    <section v-for="g in groups" :key="g.id" class="border-b border-line">
      <h2>
        <button type="button" class="flex min-h-11 w-full items-start gap-2.5 px-gutter py-3 text-start" :aria-expanded="isOpen(g.id)" @click="toggle(g.id)">
          <UiIcon :name="isOpen(g.id) ? 'chevronDown' : 'chevronRight'" :size="16" class="mt-0.5 shrink-0 text-muted" />
          <span class="min-w-0"><span class="block font-semibold">{{ t(`ff.areas.${g.id}`) }} <span class="font-normal text-muted">· {{ w.num(g.rows.length) }}</span></span><span v-if="!isOpen(g.id)" class="block text-caption text-muted">{{ areaLine(g.rows) }}</span></span>
        </button>
      </h2>
      <ul v-if="isOpen(g.id)">
        <li v-for="f in g.rows" :key="f.feature" class="border-t border-line-soft">
          <NuxtLink :to="`/features/${f.feature}`" class="flex items-center gap-3 px-gutter py-3 hover:bg-surface-hover">
            <span class="min-w-0 flex-1">
              <span class="block font-semibold">{{ w.name(f.feature) }}</span>
              <span class="block text-caption" :class="f.emergency_at ? 'text-danger' : 'text-muted'">{{ [w.where(f), ...w.whereSub(f), t('ff.onFor', { n: w.num(f.on) })].join(' · ') }}</span>
              <span v-if="f.next_change" class="mt-0.5 flex items-center gap-1 text-caption text-indigo"><UiIcon name="calendar" :size="12" />{{ w.nextChange(f) }}</span>
            </span>
            <UiChip v-if="f.stage" :tone="stageTone(f.stage)">{{ w.stage(f.stage) }}</UiChip>
            <UiIcon name="chevronRight" :size="16" class="shrink-0 text-muted" />
          </NuxtLink>
        </li>
      </ul>
    </section>
  </div>
</template>
