<script setup lang="ts">
import { formatUsd } from '../../analytics/utils/reports'
import type { AutomationNumbers } from '../composables/useAutomations'
import { codeKey, statusTone, type Automation } from '../utils/automations'

/**
 * The automations (W41): from 768 px a table whose rows can be dragged (or moved from their menu) into the order they
 * answer in; on a phone the drawn list. Its own component: typing in the search does not redraw it.
 */
const props = defineProps<{ rows: Automation[]; numbers: Record<string, AutomationNumbers> | null; busy: string | null; movable: boolean; phone: boolean }>()
const emit = defineEmits<{ toggle: [a: Automation, on: boolean]; archive: [a: Automation]; move: [from: number, to: number] }>()
const { t, te, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const mayEdit = computed(() => can('automations.automations.manage') && !session.suspended)
const num = (n?: number | null) => formatNumber(n ?? 0, locale.value)
const starts = (a: Automation) => (a.trigger && te(`automations.triggers.${a.trigger}.title`) ? t(`automations.triggers.${a.trigger}.title`) : t('automations.triggers.none'))
const of = (a: Automation) => props.numbers?.[a.id]
const ran = (a: Automation) => !!props.numbers && a.published_version !== null
const share = (a: Automation) => { const n = of(a); return n?.runs ? formatPercent(n.completed / n.runs, locale.value, 0) : '' }
const total = computed(() => props.rows.reduce((s, a) => { const n = of(a); return { live: s.live + a.live_runs, runs: s.runs + (n?.runs ?? 0), completed: s.completed + (n?.completed ?? 0), messages: s.messages + (n?.messages ?? 0), cost: s.cost + (n?.cost_micros ?? 0) } }, { live: 0, runs: 0, completed: 0, messages: 0, cost: 0 }))
const errorCode = (a: Automation) => (a.last_error ? t(codeKey((a.last_error as { code?: unknown }).code)) : null)

const dragged = ref<number | null>(null)
const over = ref<number | null>(null)
function drop(i: number) {
  if (dragged.value !== null && dragged.value !== i) emit('move', dragged.value, i)
  dragged.value = over.value = null
}
</script>

<template>
  <ul v-if="phone" class="border-y border-line">
    <li v-for="(a, i) in rows" :key="a.id" class="flex items-start gap-3 border-b border-line-soft py-3 last:border-b-0">
      <UiSwitch class="mt-0.5" :model-value="a.status === 'active'" hide-label :label="t('automations.switch', { name: a.name })" :disabled="!mayEdit || !a.published_version || a.status === 'archived' || !!busy" :loading="busy === a.id" @update:model-value="(on) => emit('toggle', a, on)" />
      <NuxtLink :to="`/automations/${a.id}`" class="min-w-0 flex-1">
        <span class="block font-medium break-words"><bdi>{{ a.name }}</bdi></span>
        <span class="block text-caption text-muted">{{ starts(a) }}</span>
        <span class="mt-1 flex flex-wrap gap-1">
          <UiChip :tone="statusTone(a.status)">{{ t(`automations.status.${a.status}`) }}</UiChip>
          <UiChip v-if="a.published_version" tone="out"><span dir="ltr">v{{ a.published_version }}</span></UiChip>
          <UiChip v-if="a.published_version && a.draft_changed" tone="warn">{{ t('automations.unpublished') }}</UiChip>
        </span>
        <span v-if="ran(a)" class="mt-1.5 block text-caption text-soft">{{ t('automations.col.live') }} <strong class="font-semibold text-ink">{{ num(a.live_runs) }}</strong> · {{ t('automations.col.runs') }} <strong class="font-semibold text-ink">{{ num(of(a)?.runs) }}</strong> · {{ t('automations.col.finished') }} <strong class="font-semibold text-ink">{{ num(of(a)?.completed) }}</strong> {{ share(a) }}</span>
        <span v-if="ran(a)" class="block text-caption text-muted">{{ t('automations.messages', { n: num(of(a)?.messages) }, of(a)?.messages ?? 0) }} · <bdi>{{ formatUsd(of(a)?.cost_micros ?? 0, locale) }}</bdi></span>
        <span v-if="errorCode(a)" class="mt-0.5 block text-caption text-danger">{{ errorCode(a) }}</span>
      </NuxtLink>
      <AutomationRowMenu :automation="a" :index="i" :count="rows.length" :movable="movable" @archive="emit('archive', a)" @move="(to) => emit('move', i, to)" />
    </li>
  </ul>

  <div v-else class="relative overflow-x-auto rounded-card border border-line bg-surface">
    <table class="w-full text-start">
      <caption class="sr-only">{{ t('automations.title') }}</caption>
      <thead class="border-b border-line bg-surface-page text-caption text-muted">
        <tr>
          <th scope="col" class="py-2 ps-4 pe-3 text-start font-medium">{{ t('automations.col.name') }}</th>
          <th scope="col" class="px-3 py-2 text-start font-medium">{{ t('automations.col.status') }}</th>
          <th v-for="c in ['live', 'runs', 'finished', 'messages', 'cost']" :key="c" scope="col" class="px-3 py-2 text-end font-medium whitespace-nowrap" :class="c === 'messages' || c === 'cost' ? 'max-desk:hidden' : ''">{{ t(`automations.col.${c}`) }}</th>
          <th scope="col" class="px-3 py-2 text-start font-medium max-desk:hidden">{{ t('automations.col.look') }}</th>
          <th scope="col" class="px-3 py-2 text-start font-medium">{{ t('automations.col.on') }}</th>
          <th scope="col" class="py-2 ps-1 pe-3"><span class="sr-only">{{ t('campaigns.menu.label') }}</span></th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="(a, i) in rows" :key="a.id" class="border-b border-line-soft last:border-b-0 hover:bg-surface-hover" :class="[over === i && dragged !== null && dragged !== i ? 'bg-surface-selected' : '', dragged === i ? 'opacity-55' : '']"
          :draggable="movable && mayEdit" @dragstart="dragged = i" @dragover="dragged !== null && ($event.preventDefault(), (over = i))" @dragend="dragged = over = null" @drop.prevent="drop(i)"
        >
          <th scope="row" class="py-2.5 ps-4 pe-3 text-start font-normal" :class="movable && mayEdit ? 'cursor-grab' : ''">
            <NuxtLink :to="`/automations/${a.id}`" draggable="false" class="relative font-semibold break-words hit-44 hover:underline"><bdi>{{ a.name }}</bdi></NuxtLink>
            <span class="block text-caption text-muted">{{ starts(a) }}</span>
          </th>
          <td class="px-3 py-2.5">
            <span class="flex flex-wrap items-center gap-1">
              <UiChip :tone="statusTone(a.status)">{{ t(`automations.status.${a.status}`) }}</UiChip><span v-if="a.published_version" class="text-caption text-muted" dir="ltr">v{{ a.published_version }}</span>
              <UiChip v-if="a.published_version && a.draft_changed" tone="warn">{{ t('automations.unpublished') }}</UiChip>
            </span>
          </td>
          <td class="px-3 py-2.5 text-end">{{ a.published_version ? num(a.live_runs) : '—' }}</td>
          <td class="px-3 py-2.5 text-end">{{ ran(a) ? num(of(a)?.runs) : '—' }}</td>
          <td class="px-3 py-2.5 text-end">{{ ran(a) ? num(of(a)?.completed) : '—' }}<span v-if="ran(a) && share(a)" class="block text-caption text-muted">{{ share(a) }}</span></td>
          <td class="px-3 py-2.5 text-end max-desk:hidden">{{ ran(a) ? num(of(a)?.messages) : '—' }}</td>
          <td class="px-3 py-2.5 text-end whitespace-nowrap max-desk:hidden"><bdi>{{ ran(a) ? formatUsd(of(a)?.cost_micros ?? 0, locale) : '—' }}</bdi></td>
          <td class="max-w-44 px-3 py-2.5 text-caption text-muted max-desk:hidden">
            <NuxtLink v-if="of(a)?.failed" :to="{ path: `/automations/${a.id}/runs`, query: { status: 'failed' } }" class="relative hit-44"><UiChip tone="bad">{{ t('automations.failedN', { n: num(of(a)!.failed) }) }}</UiChip></NuxtLink>
            <span v-if="errorCode(a)" class="block">{{ errorCode(a) }}</span>
            <template v-if="!of(a)?.failed && !a.last_error">—</template>
          </td>
          <td class="px-3 py-2.5"><UiSwitch :model-value="a.status === 'active'" hide-label :label="t('automations.switch', { name: a.name })" :disabled="!mayEdit || !a.published_version || a.status === 'archived' || !!busy" :loading="busy === a.id" @update:model-value="(on) => emit('toggle', a, on)" /></td>
          <td class="py-2.5 ps-1 pe-3 text-end"><AutomationRowMenu :automation="a" :index="i" :count="rows.length" :movable="movable" @archive="emit('archive', a)" @move="(to) => emit('move', i, to)" /></td>
        </tr>
      </tbody>
      <tfoot v-if="numbers && rows.length > 1" class="border-t border-line bg-surface-page font-semibold">
        <tr>
          <th scope="row" class="py-2.5 ps-4 pe-3 text-start font-semibold" colspan="2">{{ t('automations.count', { n: num(rows.length) }, rows.length) }}</th>
          <td class="px-3 py-2.5 text-end">{{ num(total.live) }}</td><td class="px-3 py-2.5 text-end">{{ num(total.runs) }}</td><td class="px-3 py-2.5 text-end">{{ num(total.completed) }}</td>
          <td class="px-3 py-2.5 text-end max-desk:hidden">{{ num(total.messages) }}</td><td class="px-3 py-2.5 text-end whitespace-nowrap max-desk:hidden"><bdi>{{ formatUsd(total.cost, locale) }}</bdi></td>
          <td class="max-desk:hidden" /><td colspan="2" />
        </tr>
      </tfoot>
    </table>
  </div>
</template>
