<script setup lang="ts">
/** One order with its refusal risk: the reasons behind the score, the deposit it asked for and its timeline. Sample data. */
const { t, locale } = useI18n()
const { list } = useCopy()
const money = useMoney()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))
const order = SAMPLE_ORDERS[0]! // #1048, EGP 1,250, risk 72
const reasons = computed(() => list('visual.risk.reasons'))
const timeline = computed(() => list<{ title: string; meta: string }>('mock.order.timeline'))
const ICONS = ['card', 'bell', 'pen', 'chat', 'check', 'orders'] as const
const totals = computed(() => [
  [t('mock.order.subtotal'), money(order.amount - 60)], [t('mock.order.shipping'), money(60)], [t('board.total'), money(order.amount)],
  [t('mock.deposit'), money(200)], [t('mock.collect'), money(order.amount - 200)],
] as const)
const levels = [{ k: 'high', n: 4 }, { k: 'medium', n: 8 }, { k: 'low', n: 11 }] as const
</script>

<template>
  <MockFrame :label="t('visual.risk.cardLabel')" active="orders">
    <div class="flex h-14 items-center gap-2.5 border-b border-line px-5">
      <span class="text-muted">{{ t('mock.orders.title') }} /</span><strong class="text-[19px] font-bold"><bdi dir="ltr">#{{ order.id }}</bdi></strong>
      <span class="chip chip-warn">{{ t('visual.risk.awaiting') }}</span><span class="chip chip-bad">{{ t('visual.risk.high') }}</span>
      <span class="ms-auto rounded-control border border-outline px-3 py-1">{{ t('mock.order.openChat') }}</span><span class="rounded-control bg-indigo px-3 py-1 font-medium text-white">{{ t('mock.confirmOrder') }}</span>
    </div>
    <div class="grid h-full grid-cols-[minmax(0,1fr)_340px] gap-3.5 bg-surface-page p-3.5">
      <div class="space-y-3.5">
        <div class="card p-4">
          <div class="flex items-center justify-between"><strong class="font-semibold">{{ t('mock.order.items') }}</strong><span class="text-caption text-muted">{{ t('visual.stores.from', { store: 'Shopify' }) }}</span></div>
          <div class="mt-3 flex items-center gap-3 border-b border-line-soft pb-3"><span class="size-10 rounded-control bg-clay-bg" /><div class="flex-1">{{ t('mock.item') }}<div class="text-caption text-muted">{{ t('mock.itemMeta') }}</div></div><strong class="font-semibold"><bdi>{{ money(order.amount - 60) }}</bdi></strong></div>
          <div class="ms-auto mt-3 max-w-[260px] space-y-1"><div v-for="([label, value], i) in totals" :key="i" class="flex justify-between" :class="i === 2 ? 'font-semibold' : ''"><span :class="i === 2 ? '' : 'text-muted'">{{ label }}</span><bdi>{{ value }}</bdi></div></div>
        </div>
        <div class="card p-4">
          <strong class="font-semibold">{{ t('mock.order.timelineTitle') }}</strong>
          <ol class="mt-3 space-y-3.5">
            <li v-for="(e, i) in timeline" :key="i" class="flex items-start gap-3">
              <span class="grid size-7 flex-none place-items-center rounded-full" :class="i === 0 ? 'bg-warning-bg text-warning' : 'bg-indigo-soft text-indigo'"><MockIcon :name="ICONS[i]!" class="!size-3.5" /></span>
              <div class="min-w-0 flex-1"><div class="font-medium">{{ e.title }}</div><div class="text-caption text-muted">{{ e.meta }}</div></div>
              <VisualPin v-if="i === 1" :n="2" />
            </li>
          </ol>
        </div>
      </div>
      <div class="space-y-3.5">
        <div class="card flex items-center gap-3 p-4"><MockAvatar :name="order.name[lang]" /><div class="min-w-0"><strong class="font-semibold">{{ order.name[lang] }}</strong><div class="text-caption text-muted">{{ order.city[lang] }}</div></div></div>
        <div class="card p-4">
          <div class="flex items-center justify-between"><strong class="font-semibold">{{ t('visual.risk.label') }}</strong><span><strong class="text-[23px] font-bold text-danger">{{ order.risk }}</strong> <span class="text-caption text-muted">{{ t('visual.risk.of') }}</span></span></div>
          <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-surface-sunken"><div class="h-full rounded-full bg-alert" :style="{ width: `${order.risk}%` }" /></div>
          <div v-for="(r, i) in reasons" :key="i" class="flex items-center gap-2 border-b border-line-soft py-2"><span class="size-1.5 rounded-full bg-alert" /><span class="flex-1">{{ r }}</span><VisualPin v-if="i === 0" :n="1" /></div>
          <p class="mt-2.5 text-caption text-muted">{{ t('visual.risk.limit') }}</p>
        </div>
        <div class="card p-4">
          <div class="flex items-center gap-2"><strong class="flex-1 font-semibold">{{ t('mock.order.byRisk') }}</strong><VisualPin :n="3" /></div>
          <div class="mt-3 flex gap-1.5"><span v-for="(l, i) in levels" :key="l.k" class="rounded-control border px-2.5 py-0.5 whitespace-nowrap" :class="i === 0 ? 'border-indigo-soft bg-indigo-soft font-medium text-indigo-strong' : 'border-outline'">{{ t(`board.riskLevels.${l.k}`) }} · {{ l.n }}</span></div>
        </div>
      </div>
    </div>
  </MockFrame>
</template>
