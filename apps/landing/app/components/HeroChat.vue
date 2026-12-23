<script setup lang="ts">
/**
 * The hero's live chat: an order is confirmed in WhatsApp, step by step, then the loop restarts.
 * Steps: 0 empty · 1 order bar · 2 store typing · 3 message sent · 4 read
 *        5 customer typing · 6 customer confirms · 7 Trik'd (the chip turns lime, the third tick draws).
 * The server renders the finished chat (step 7): the drawing as approved, and what shows without JavaScript.
 */
const props = withDefaults(defineProps<{ tilt?: boolean; loop?: boolean }>(), { tilt: true, loop: true })

const { t } = useI18n()
const reduced = useReducedMotion()
const root = ref<HTMLElement | null>(null)
const step = ref(7)

// ms spent on each step before the next: Trik'd about 4.5 s after a loop starts, then a long hold.
const TIMELINE = [400, 600, 1000, 650, 750, 900, 650, 4800]
let timer: ReturnType<typeof setTimeout> | undefined
const visible = ref(false)

function schedule() {
  clearTimeout(timer)
  if (!visible.value || reduced.value) return
  timer = setTimeout(() => {
    if (step.value >= 7) {
      if (!props.loop) return
      step.value = 0
    } else {
      step.value++
    }
    schedule()
  }, TIMELINE[step.value])
}

useIntersectionObserver(root, ([entry]) => {
  visible.value = !!entry?.isIntersecting
  if (reduced.value) {
    step.value = 7
    return
  }
  if (visible.value) schedule()
  else clearTimeout(timer)
})
const docVisible = useDocumentVisibility()
watch(docVisible, (v) => (v === 'visible' ? schedule() : clearTimeout(timer)))
watch(reduced, (r) => { if (r) { clearTimeout(timer); step.value = 7 } else schedule() })
onBeforeUnmount(() => clearTimeout(timer))

const confirmed = computed(() => step.value >= 7)
// the mark on the order bar: sent, read, Trik'd
const ticks = computed<1 | 2 | 3>(() => (step.value >= 7 ? 3 : step.value >= 4 ? 2 : 1))

// Tilts up to 4 degrees toward a mouse pointer.
const { style: tiltStyle, move, leave } = useTilt(4)
</script>

<template>
  <div ref="root" :data-step="step" @pointermove="tilt && move($event)" @pointerleave="tilt && leave()">
    <div
      class="card overflow-hidden text-[14px] leading-normal shadow-3 transition-transform duration-700 ease-out-expo will-change-transform"
      :style="tilt ? tiltStyle : undefined"
      role="img"
      :aria-label="t('chat.label')"
    >
      <!-- Conversation header -->
      <div class="flex items-center gap-2.5 border-b border-line px-4 py-2.5">
        <span class="grid size-8 flex-none place-items-center rounded-full bg-clay-bg text-[13px] font-semibold text-clay">{{ t('chat.name').charAt(0) }}</span>
        <div class="min-w-0 flex-1">
          <div class="font-semibold">{{ t('chat.name') }}</div>
          <div class="truncate text-caption text-muted">
            <span v-if="step === 5" class="text-indigo">{{ t('chat.typing') }}…</span>
            <span v-else>{{ t('chat.meta') }}</span>
          </div>
        </div>
        <span :key="String(confirmed)" class="chip" :class="confirmed ? 'chip-trik ring-once' : 'chip-warn'">{{ confirmed ? t('board.steps.trikd') : t('chat.pending') }}</span>
      </div>

      <!-- The order -->
      <div class="flex items-center gap-3 border-b border-indigo-soft bg-surface-selected px-4 py-2.5">
        <BrandMark :key="ticks" :ticks="ticks" :size="26" :draw="step > 0" class="flex-none" />
        <div class="min-w-0 flex-1">
          <strong class="font-semibold">{{ t('chat.orderWord') }} <bdi dir="ltr">{{ t('chat.number') }}</bdi></strong> · {{ t('chat.amount') }}
          <div class="text-caption" :class="confirmed ? 'text-success' : 'text-muted'">{{ confirmed ? t('chat.ready') : t('chat.waiting') }}</div>
        </div>
      </div>

      <!-- min-height: the finished chat's height, so nothing below moves while the messages arrive -->
      <div class="flex min-h-[236px] flex-col gap-3 p-4">
        <!-- Store typing -->
        <div v-if="step === 2" class="typing flex w-14 items-center justify-center gap-1 self-start rounded-card bg-surface-selected px-3 py-3 text-indigo">
          <span /><span /><span />
        </div>

        <!-- Store message -->
        <div v-if="step >= 3" class="rise flex gap-2.5">
          <span class="grid size-[30px] flex-none place-items-center rounded-full bg-surface-inverse text-[12px] font-semibold text-white">{{ t('chat.store').charAt(0) }}</span>
          <div class="max-w-[82%]">
            <div class="mb-1 text-caption font-semibold">{{ t('chat.store') }}</div>
            <div class="rounded-card border border-indigo-soft bg-surface-selected px-3 py-2">
              {{ t('chat.message') }}
              <div class="mt-2 flex gap-1.5">
                <span class="chip px-2.5 py-0.5 transition-colors duration-base" :class="step >= 6 ? 'bg-indigo text-white' : 'chip-out bg-surface'">{{ t('chat.confirm') }}</span>
                <span class="chip chip-out bg-surface px-2.5 py-0.5">{{ t('chat.edit') }}</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Customer typing -->
        <div v-if="step === 5" class="typing ms-10 flex w-14 items-center justify-center gap-1 self-start rounded-card border border-line px-3 py-3 text-muted">
          <span /><span /><span />
        </div>

        <!-- Customer reply -->
        <div v-if="step >= 6" class="rise flex gap-2.5">
          <span class="grid size-[30px] flex-none place-items-center rounded-full bg-clay-bg text-[12px] font-semibold text-clay">{{ t('chat.name').charAt(0) }}</span>
          <div class="max-w-[82%]">
            <div class="mb-1 text-caption font-semibold">{{ t('chat.name') }}</div>
            <div class="rounded-card border border-line bg-surface px-3 py-2">{{ t('chat.reply') }}</div>
          </div>
        </div>

        <!-- Trik'd -->
        <div v-if="confirmed" class="rise text-center text-caption text-muted">{{ t('chat.trikd') }}</div>
      </div>
    </div>
  </div>
</template>
