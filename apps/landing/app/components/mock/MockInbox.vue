<script setup lang="ts">
/** The inbox: the chats, one conversation and its order card. Sample data. */
const { t, locale } = useI18n()
const { list } = useCopy()
const money = useMoney()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))
const orders = SAMPLE_ORDERS.slice(0, 4)
const mona = orders[0]!
const snippets = computed(() => list('visual.inbox.snippets'))
const statuses = computed(() => list('visual.inbox.statuses'))
const agents = computed(() => list('visual.inbox.agents'))
const TONES = ['chip-warn', 'chip-info', 'chip-mute', 'chip-ok']
const TIMES = ['10:44', '10:40', '10:31', '09:58']
const queues = computed(() => list('mock.inbox.queues'))
const orderQueues = computed(() => list('mock.inbox.orderQueues'))
const COUNTS = [47, 7, 3, 1, 4]
const ORDER_COUNTS = [23, 5, 4, 9]
const facts = computed(() => [[4, t('mock.inbox.orders')], [2, t('mock.inbox.delivered')], [2, t('mock.inbox.refused')]] as const)
</script>

<template>
  <MockFrame :label="t('visual.inbox.label')" active="chat">
    <template #side>
      <div class="flex items-center gap-2 px-1 pb-3">
        <span class="grid size-6 place-items-center rounded-control bg-surface-inverse text-[11px] font-bold text-white">{{ t('chat.store').charAt(0) }}</span>
        <strong class="min-w-0 flex-1 truncate font-semibold">{{ t('chat.store') }}</strong>
        <VisualPin :n="3" />
      </div>
      <MockGroup :title="t('mock.inbox.title')" :on="1" :items="queues.map((label, i) => ({ label, n: COUNTS[i] }))" />
      <MockGroup :title="t('mock.inbox.ordersTitle')" :items="orderQueues.map((label, i) => ({ label, n: ORDER_COUNTS[i] }))" />
      <MockGroup :title="t('mock.inbox.team')" :items="agents.map((label, i) => ({ label, n: [7, 9, 5][i] }))" />
    </template>

    <div class="flex h-full">
      <!-- the chats -->
      <div class="w-[272px] flex-none border-e border-line">
        <div class="flex h-14 items-center gap-2 border-b border-line px-3.5"><strong class="font-semibold">{{ queues[1] }}</strong><span class="text-muted">7</span><VisualPin :n="3" class="ms-auto desk:hidden" /></div>
        <div class="border-b border-line p-3"><div class="flex items-center gap-2 rounded-control border border-outline px-2.5 py-1.5 text-muted"><MockIcon name="search" /><span class="truncate">{{ t('mock.inbox.search') }}</span></div></div>
        <div v-for="(o, i) in orders" :key="o.id" class="flex gap-2.5 border-s-[3px] border-b border-b-line-soft px-3 py-3" :class="i === 0 ? 'border-s-indigo bg-surface-selected' : 'border-s-transparent'">
          <MockAvatar :name="o.name[lang]" :tint="i" />
          <div class="min-w-0 flex-1">
            <div class="flex justify-between gap-2"><strong class="truncate font-semibold">{{ o.name[lang] }}</strong><span class="text-caption text-muted">{{ TIMES[i] }}</span></div>
            <div class="truncate text-caption text-muted">{{ snippets[i] }}</div>
            <div class="mt-1.5 flex gap-1.5"><span class="chip chip-out"><bdi dir="ltr">#{{ o.id }}</bdi></span><span class="chip" :class="TONES[i]">{{ statuses[i] }}</span></div>
          </div>
        </div>
      </div>

      <!-- the conversation -->
      <div class="flex min-w-0 flex-1 flex-col">
        <div class="flex h-14 flex-none items-center gap-2.5 border-b border-line px-4">
          <MockAvatar :name="mona.name[lang]" />
          <div class="min-w-0 flex-1"><div class="font-semibold">{{ mona.name[lang] }}</div><div class="text-caption text-muted">{{ t('chat.meta') }}</div></div>
          <span class="rounded-control border border-outline px-2.5 py-0.5">{{ agents[0] }}</span>
        </div>
        <div class="flex flex-none items-center gap-3 border-b border-indigo-soft bg-surface-selected px-4 py-2.5">
          <BrandMark :ticks="2" :size="24" />
          <div class="min-w-0 flex-1"><strong class="font-semibold">{{ t('chat.orderWord') }} <bdi dir="ltr">#{{ mona.id }}</bdi></strong> · <bdi>{{ money(mona.amount) }}</bdi><div class="text-caption text-warning">{{ t('mock.inbox.depositPending') }}</div></div>
          <VisualPin :n="1" class="desk:hidden" />
          <span class="rounded-control bg-indigo px-3 py-1 font-medium text-white">{{ t('mock.confirmOrder') }}</span>
        </div>
        <div class="flex flex-1 flex-col gap-3.5 overflow-hidden p-4">
          <div class="max-w-[86%]"><div class="mb-1 text-caption text-muted"><strong class="font-semibold text-text">{{ t('chat.store') }}</strong> · 10:30</div><div class="rounded-card border border-indigo-soft bg-surface-selected px-3 py-2">{{ t('chat.message') }}</div></div>
          <div class="max-w-[86%]"><div class="mb-1 text-caption text-muted"><strong class="font-semibold text-text">{{ mona.name[lang] }}</strong> · 10:42</div><div class="inline-block rounded-card border border-line px-3 py-2">{{ t('mock.inbox.change') }}</div></div>
          <div class="text-center text-caption text-muted">{{ t('mock.inbox.changed') }}</div>
          <div class="max-w-[86%]"><div class="mb-1 text-caption text-muted"><strong class="font-semibold text-text">{{ agents[0] }}</strong> · 10:44</div><div class="rounded-card border border-indigo-soft bg-surface-selected px-3 py-2">{{ t('mock.inbox.answer') }}</div></div>
          <div class="max-w-[86%]"><div class="mb-1 text-caption text-muted"><strong class="font-semibold text-text">{{ agents[1] }}</strong> · {{ t('mock.inbox.note') }}</div><div class="rounded-card border border-warning bg-warning-bg px-3 py-2">{{ t('mock.inbox.noteBody') }}</div></div>
        </div>
        <div class="flex-none border-t border-line p-3">
          <div class="mb-2 flex items-center gap-2 text-caption"><strong class="flex-1 font-semibold text-indigo">{{ t('mock.inbox.reply') }}</strong><VisualPin :n="2" /><span class="flex items-center gap-1 text-warning"><MockIcon name="clock" class="!size-3.5" />{{ t('visual.inbox.window') }}</span></div>
          <div class="flex items-center gap-2 rounded-card border border-outline px-3 py-2 text-muted"><span class="min-w-0 flex-1 truncate">{{ t('mock.inbox.placeholder') }}</span><span class="rounded-control bg-indigo px-3 py-1 font-medium text-white">{{ t('mock.inbox.send') }}</span></div>
        </div>
      </div>

      <!-- the order card -->
      <div class="hidden w-[256px] flex-none space-y-2.5 border-s border-line bg-surface-page p-2.5 desk:block">
        <div class="card p-3">
          <div class="flex items-center gap-2.5"><MockAvatar :name="mona.name[lang]" /><strong class="min-w-0 flex-1 font-semibold">{{ mona.name[lang] }}</strong><VisualPin :n="1" /></div>
          <div class="mt-3 grid grid-cols-3 gap-1.5 text-center">
            <div v-for="([n, label], i) in facts" :key="i" class="rounded-control py-1.5" :class="i === 2 ? 'bg-danger-bg text-danger' : 'bg-surface-sunken'"><strong class="block font-semibold">{{ n }}</strong><span class="text-[11.5px]" :class="i === 2 ? '' : 'text-muted'">{{ label }}</span></div>
          </div>
        </div>
        <div class="card p-3">
          <div class="flex items-center justify-between"><strong class="font-semibold">{{ t('chat.orderWord') }} <bdi dir="ltr">#{{ mona.id }}</bdi></strong><span class="chip chip-warn">{{ statuses[0] }}</span></div>
          <div class="mt-3 flex items-center gap-2.5"><span class="size-8 rounded-control bg-clay-bg" /><div class="min-w-0 flex-1">{{ t('mock.item') }}<div class="text-caption text-muted">{{ t('mock.itemMeta') }}</div></div></div>
          <div class="mt-3 flex justify-between border-t border-line-soft pt-2.5"><span class="text-muted">{{ t('visual.risk.label') }}</span><strong class="font-semibold text-danger">{{ mona.risk }}</strong></div>
          <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-sunken"><div class="h-full rounded-full bg-alert" :style="{ width: `${mona.risk}%` }" /></div>
          <div class="mt-3 flex justify-between"><span class="text-muted">{{ t('mock.deposit') }}</span><bdi>{{ money(200) }}</bdi></div>
          <div class="mt-1 flex justify-between"><span class="text-muted">{{ t('mock.collect') }}</span><strong class="font-semibold"><bdi>{{ money(mona.amount - 200) }}</bdi></strong></div>
        </div>
      </div>
    </div>
  </MockFrame>
</template>
