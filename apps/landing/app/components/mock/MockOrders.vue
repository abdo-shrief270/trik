<script setup lang="ts">
/** The orders list: every store and the chat in one place, each order once. Sample data. */
const { t, locale } = useI18n()
const { list } = useCopy()
const money = useMoney()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))
const SOURCES = ['Shopify', 'EasyOrders', 'chat', 'Shopify', 'EasyOrders', 'Shopify', 'chat', 'Shopify'] as const
const TONES = ['chip-trik', 'chip-info', 'chip-warn', 'chip-warn', 'chip-mute', 'chip-trik', 'chip-info', 'chip-info']
const STEPS: LadderStep[] = ['trikd', 'whatsapp', 'deposit', 'reminder', 'call', 'trikd', 'whatsapp', 'whatsapp']
const rows = SAMPLE_ORDERS.map((o, i) => ({ ...o, source: SOURCES[i]!, tone: TONES[i]!, step: STEPS[i]! })).sort((a, b) => b.id - a.id)
const status = computed(() => list('mock.orders.status'))
const COUNTS = [186, 6, 23, 5, 41, 104, 7]
</script>

<template>
  <MockFrame :label="t('visual.stores.label')" active="orders">
    <template #side>
      <strong class="block px-2 pb-2 font-semibold">{{ t('mock.board.filters') }}</strong>
      <MockGroup :title="t('mock.orders.statusTitle')" :on="0" :items="status.map((label, i) => ({ label, n: COUNTS[i] }))" />
      <MockGroup :title="t('mock.orders.source')" :items="[{ label: 'Shopify', n: 98 }, { label: 'EasyOrders', n: 57 }, { label: t('visual.stores.whatsapp'), n: 31 }]" />
    </template>
    <div class="flex h-14 items-center gap-2.5 border-b border-line px-5">
      <strong class="text-[19px] font-bold">{{ t('mock.orders.title') }}</strong><span class="text-muted">{{ COUNTS[0] }}</span>
      <span class="ms-auto" /><VisualPin :n="2" /><span class="flex items-center gap-1.5 rounded-control bg-indigo px-3 py-1 font-medium text-white"><MockIcon name="plus" class="!size-3.5" />{{ t('mock.orders.create') }}</span>
    </div>
    <div class="p-5">
      <div class="flex items-center gap-2 pb-3.5"><span class="flex w-[260px] items-center gap-2 rounded-control border border-outline px-2.5 py-1.5 text-muted"><MockIcon name="search" /><span class="truncate">{{ t('mock.inbox.search') }}</span></span><span class="rounded-control border border-outline px-2.5 py-1.5">{{ t('mock.orders.allStores') }}</span></div>
      <table class="card w-full border-separate border-spacing-0 overflow-hidden">
        <thead><tr class="bg-surface-page text-caption text-muted">
          <th class="border-b border-line px-3.5 py-2 text-start font-medium"><span class="flex items-center gap-2">{{ t('board.order') }}<VisualPin :n="3" /></span></th><th class="border-b border-line px-3.5 py-2 text-start font-medium"><span class="flex items-center gap-2">{{ t('mock.orders.source') }}<VisualPin :n="1" /></span></th><th class="border-b border-line px-3.5 py-2 text-start font-medium">{{ t('board.customer') }}</th><th class="border-b border-line px-3.5 py-2 text-start font-medium max-desk:hidden">{{ t('mock.orders.city') }}</th><th class="border-b border-line px-3.5 py-2 text-start font-medium">{{ t('board.step') }}</th><th class="border-b border-line px-3.5 py-2 text-end font-medium">{{ t('board.total') }}</th>
        </tr></thead>
        <tbody>
          <tr v-for="(o, i) in rows" :key="o.id">
            <td class="border-b border-line-soft px-3.5 py-3"><strong class="font-semibold text-indigo"><bdi dir="ltr">#{{ o.id }}</bdi></strong></td>
            <td class="border-b border-line-soft px-3.5 py-3">{{ o.source === 'chat' ? t('visual.stores.whatsapp') : o.source }}</td>
            <td class="border-b border-line-soft px-3.5 py-3"><span class="flex items-center gap-2 whitespace-nowrap"><MockAvatar :name="o.name[lang]" :tint="i" size="sm" />{{ o.name[lang] }}</span></td>
            <td class="border-b border-line-soft px-3.5 py-3 text-muted max-desk:hidden">{{ o.city[lang] }}</td>
            <td class="border-b border-line-soft px-3.5 py-3"><span class="chip" :class="o.tone">{{ t(`board.steps.${o.step}`) }}</span></td>
            <td class="border-b border-line-soft px-3.5 py-3 text-end whitespace-nowrap"><bdi>{{ money(o.amount) }}</bdi></td>
          </tr>
        </tbody>
      </table>
    </div>
  </MockFrame>
</template>
