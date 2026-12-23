<script setup lang="ts">
/** The shared inbox: a new message moves its chat to the top with one more unread. Sample data, five rows at most. */
defineProps<{ pins?: boolean }>()
const { t, locale } = useI18n()
const { list } = useCopy()
const reduced = useReducedMotion()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))

const snippets = computed(() => list('visual.inbox.snippets'))
const agents = computed(() => list('visual.inbox.agents'))
const statuses = computed(() => list('visual.inbox.statuses'))
const STATUS_TONE = ['chip-warn', 'chip-info', 'chip-mute', 'chip-ok', 'chip-mute']
const TIMES = ['10:44', '10:40', '10:31', '09:58']
const AVATAR = ['bg-clay-bg text-clay', 'bg-success-bg text-success', 'bg-indigo-soft text-indigo-strong', 'bg-haze-bg text-haze']

interface Chat { id: number; order: number; snippet: number; agent: number; unread: number; time: string }
const chats = ref<Chat[]>(SAMPLE_ORDERS.slice(0, 4).map((o, i) => ({ id: o.id, order: i, snippet: i, agent: i % 3, unread: i === 0 ? 1 : 0, time: TIMES[i]! })))
let n = 4

function arrive() {
  const i = 1 + Math.floor(Math.random() * (chats.value.length - 1))
  const [chat] = chats.value.splice(i, 1)
  chat!.unread += 1
  chat!.snippet = n++ % snippets.value.length
  chat!.time = chats.value[0]!.time
  chats.value.unshift(chat!)
}

const root = ref<HTMLElement | null>(null)
const inView = ref(false)
useIntersectionObserver(root, ([e]) => (inView.value = !!e?.isIntersecting))
const { pause, resume } = useIntervalFn(arrive, 2600, { immediate: false })
watch([inView, reduced], ([v, r]) => (v && !r ? resume() : pause()), { immediate: true })
</script>

<template>
  <div ref="root" class="card overflow-hidden text-[14px] leading-normal shadow-2" role="img" :aria-label="t('visual.inbox.label')">
    <div class="flex flex-wrap items-center gap-1.5 border-b border-line px-3 py-2.5">
      <span class="rounded-control border border-indigo-soft bg-indigo-soft px-2.5 py-0.5 text-[13px] font-medium whitespace-nowrap text-indigo-strong">{{ t('visual.inbox.allCount', { n: 7 }) }}</span>
      <span class="rounded-control border border-outline px-2.5 py-0.5 text-[13px] whitespace-nowrap">{{ t('chat.store') }} · 5</span>
      <span class="rounded-control border border-outline px-2.5 py-0.5 text-[13px] whitespace-nowrap">{{ t('visual.inbox.store2') }} · 2</span>
      <VisualPin v-if="pins" :n="3" />
    </div>
    <TransitionGroup tag="ul" move-class="transition-transform duration-glide ease-out-expo" class="relative">
      <li v-for="(c, row) in chats" :key="c.id" class="flex gap-3 border-b border-line-soft border-s-[3px] px-3.5 py-3" :class="row === 0 ? 'border-s-indigo bg-surface-selected' : 'border-s-transparent bg-surface'">
        <span class="grid size-8 flex-none place-items-center rounded-full text-[13px] font-semibold" :class="AVATAR[c.order % AVATAR.length]">{{ SAMPLE_ORDERS[c.order]!.name[lang].charAt(0) }}</span>
        <div class="min-w-0 flex-1">
          <div class="flex items-center justify-between gap-2">
            <span class="truncate font-semibold">{{ SAMPLE_ORDERS[c.order]!.name[lang] }}</span>
            <span class="flex-none text-caption text-muted" dir="ltr">{{ c.time }}</span>
          </div>
          <div class="flex items-center justify-between gap-2">
            <span :key="c.snippet" class="rise truncate text-caption text-muted">{{ snippets[c.snippet] }}</span>
            <span v-if="c.unread && !pins" :key="c.unread" class="rise grid h-4.5 min-w-4.5 flex-none place-items-center rounded-full bg-indigo px-1 text-[11px] font-bold text-white" dir="ltr">{{ c.unread }}</span>
          </div>
          <div class="mt-1.5 flex items-center gap-1.5">
            <span class="chip chip-out" dir="ltr">#{{ c.id }}</span>
            <span class="chip" :class="STATUS_TONE[c.order]">{{ statuses[c.order] }}</span>
            <VisualPin v-if="pins && row === 0" :n="1" />
            <span class="ms-auto text-caption text-muted">{{ agents[c.agent] }}</span>
          </div>
        </div>
      </li>
    </TransitionGroup>
    <div class="flex items-center gap-2 px-3.5 py-2.5 text-caption text-warning">
      <svg class="size-3.5 flex-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" /></svg>
      <span class="flex-1">{{ t('visual.inbox.window') }}</span>
      <VisualPin v-if="pins" :n="2" />
    </div>
    <div class="border-t border-line bg-surface-page px-4 py-2.5 text-caption text-muted">{{ t('board.sample') }}</div>
  </div>
</template>
