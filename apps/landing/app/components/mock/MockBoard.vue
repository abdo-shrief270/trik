<script setup lang="ts">
/** The confirmation board: the queue, the ladder of each order and the bulk actions. Sample data. */
const { t, locale } = useI18n()
const { list } = useCopy()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))
const rows = [...SAMPLE_ORDERS].sort((a, b) => b.risk - a.risk)
const picked = [1048, 1045, 1050]
const TINT = { high: 'bg-alert', medium: 'bg-risk-medium', low: 'bg-online' } as const
/** How far each order is up the ladder: message, reminder, call. */
const STEP: Record<number, number> = { 1048: 2, 1045: 3, 1051: 1, 1049: 3, 1050: 2, 1044: 2, 1047: 1, 1052: 1 }
const LADDER = ['chat', 'bell', 'phone'] as const
const queue = computed(() => list('mock.board.queue'))
const COUNTS = [23, 5, 4, 9, 61, 7]
const waits = computed(() => list('mock.board.waits'))
const levels = computed(() => [{ k: 'high', n: 4 }, { k: 'medium', n: 8 }, { k: 'low', n: 11 }] as const)
</script>

<template>
  <MockFrame :label="t('mock.board.label')" active="board">
    <template #side>
      <strong class="block px-2 pb-2 font-semibold">{{ t('mock.board.filters') }}</strong>
      <MockGroup :title="t('mock.board.queueTitle')" :on="0" :items="queue.map((label, i) => ({ label, n: COUNTS[i] }))" />
      <MockGroup :title="t('board.risk')" :items="levels.map((l) => ({ label: t(`board.riskLevels.${l.k}`), n: l.n }))" />
      <MockGroup :title="t('board.step')" :items="[{ label: t('board.steps.whatsapp'), n: 12 }, { label: t('board.steps.reminder'), n: 6 }, { label: t('board.steps.call'), n: 5 }]" />
    </template>
    <div class="flex h-14 items-center justify-between border-b border-line px-5"><strong class="text-[19px] font-bold">{{ t('mock.board.title') }}</strong><span class="rounded-control border border-outline px-3 py-1 font-medium">{{ t('howVisual.rules') }}</span></div>
    <div class="p-5">
      <div class="card overflow-hidden">
        <div class="flex items-center gap-2 border-b border-indigo-soft bg-surface-selected px-3.5 py-2.5">
          <VisualPin :n="3" />
          <strong class="me-1 font-semibold text-indigo-strong">{{ t('mock.board.selected', { n: picked.length }) }}</strong>
          <span class="rounded-control bg-indigo px-3 py-1 font-medium text-white">{{ t('board.confirm') }}</span>
          <span v-for="a in list('mock.board.actions')" :key="a" class="rounded-control border border-outline bg-surface px-3 py-1">{{ a }}</span>
        </div>
        <table class="w-full border-collapse">
          <thead><tr class="bg-surface-page text-caption text-muted">
            <th class="w-10 border-b border-line py-2" /><th class="border-b border-line px-2.5 py-2 text-start font-medium">{{ t('board.order') }}</th><th class="border-b border-line px-2.5 py-2 text-start font-medium">{{ t('board.customer') }}</th><th class="border-b border-line px-2.5 py-2 text-start font-medium">{{ t('board.risk') }}</th>
            <th class="border-b border-line px-2.5 py-2 text-start font-medium"><span class="flex items-center gap-2">{{ t('mock.board.ladder') }}<VisualPin :n="1" /></span></th><th class="border-b border-line px-2.5 py-2 text-start font-medium">{{ t('mock.board.waiting') }}</th>
          </tr></thead>
          <tbody>
            <tr v-for="(o, i) in rows" :key="o.id" :class="picked.includes(o.id) ? 'bg-surface-selected' : ''">
              <td class="border-b border-line-soft ps-3.5"><span class="grid size-4 place-items-center rounded-chip border" :class="picked.includes(o.id) ? 'border-indigo bg-indigo text-white' : 'border-line-strong'"><MockIcon v-if="picked.includes(o.id)" name="check" class="!size-3" /></span></td>
              <td class="border-b border-line-soft px-2.5 py-2.5"><strong class="font-semibold text-indigo"><bdi dir="ltr">#{{ o.id }}</bdi></strong></td>
              <td class="border-b border-line-soft px-2.5 py-2.5"><div class="flex items-center gap-2"><MockAvatar :name="o.name[lang]" :tint="i" size="sm" /><div class="min-w-0"><div class="flex items-center gap-1.5 whitespace-nowrap">{{ o.name[lang] }}<template v-if="o.id === 1048"><span class="chip chip-ok">{{ t('mock.board.edited') }}</span><VisualPin :n="2" /></template></div><div class="text-caption whitespace-nowrap text-muted">{{ o.city[lang] }}</div></div></div></td>
              <td class="border-b border-line-soft px-2.5 py-2.5"><div class="flex items-center gap-2"><strong class="w-5 font-semibold">{{ o.risk }}</strong><span class="h-1.5 w-10 overflow-hidden rounded-full bg-surface-sunken"><span class="block h-full" :class="TINT[riskLevel(o.risk)]" :style="{ width: `${o.risk}%` }" /></span><span class="text-caption text-muted">{{ t(`board.riskLevels.${riskLevel(o.risk)}`) }}</span></div></td>
              <td class="border-b border-line-soft px-2.5 py-2.5"><span class="flex gap-1.5"><span v-for="(s, k) in LADDER" :key="s" class="grid size-6 place-items-center rounded-control border" :class="k < STEP[o.id]! - 1 ? 'border-success bg-success-bg text-success' : k === STEP[o.id]! - 1 ? 'border-indigo bg-indigo-soft text-indigo' : 'border-line text-muted'"><MockIcon :name="s" class="!size-3.5" /></span></span></td>
              <td class="border-b border-line-soft px-2.5 py-2.5 text-caption whitespace-nowrap text-soft">{{ waits[i] }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </MockFrame>
</template>
