<script setup lang="ts">
import type { PropType } from 'vue'
import type { TrikHandle, TrikPalette, TrikScene } from '../utils/trik3d'

/**
 * The 3D mark and the small parcel (M8): the one place the product has depth. `scene`:
 * `mark` (the three ticks on their tile), `success` (the mark, its third tick drawing once: work is finished),
 * `parcel` (an order on its way) and `empty` (the parcel, floating: before the first order).
 *
 *   <UiTrik3D scene="success" :size="120" />
 *
 * Where: sign-in, onboarding, large empty states, the landing hero, and once after the first order is ever
 * confirmed. Never in the inbox, a table, an order list or an HQ data page, and never more than one per screen.
 *
 * How it loads: the flat drawing is on screen from the first frame, at the same size (no layout shift). WebGL comes
 * after the page is usable (an idle moment), only once the drawing is visible, in its own chunk (`three` is never
 * in the first bundle). It turns slowly and leans toward a mouse pointer, stops while it is off screen or the tab
 * is hidden, caps the pixel ratio at 2, and frees everything on unmount.
 *
 * The flat drawing stays when: reduced motion is on, the browser asks to save data, there is no WebGL, the device
 * is small (under 4 GB or 4 cores), the size is under 40 px, or loading fails. Decorative unless `label` names it.
 * It is not mirrored in Arabic.
 */
const props = defineProps({
  scene: { type: String as PropType<TrikScene>, default: 'mark' },
  size: { type: Number, default: 120 },
  label: { type: String, default: undefined },
  /** Draw it in 3D but never move (a small one in a narrow panel). */
  still: { type: Boolean, default: false },
})
const root = ref<HTMLElement | null>(null)
const canvas = ref<HTMLCanvasElement | null>(null)
const live = ref(false) // the canvas has drawn: fade it in over the flat drawing
const reduced = useReducedMotion()
const visible = useInView(root)
let handle: TrikHandle | null = null
let idle = 0
let cancelled = false
let loading = false
const epoch = ref(0) // a WebGL canvas cannot be used again once its context was let go: a new drawing gets a new canvas
// The flat drawing of the mark. Its third tick is lime: the mark is one of the two places lime belongs.
const TICKS = [
  { d: 'M3 19 L11 27 L27 9', top: '3d-tick-1', side: '3d-slab-shade' },
  { d: 'M15 19 L23 27 L39 9', top: '3d-tick-2', side: '3d-tick-1' },
  { d: 'M27 19 L35 27 L51 9', top: 'lime', side: '3d-lime-shade' },
] as const
const offset = (i: number, n: number) => `translate(${(2.3 * (2 - i) - 0.255 * n).toFixed(2)} ${(3.5 * (2 - i) - 0.389 * n).toFixed(2)})`
const isMark = computed(() => props.scene === 'mark' || props.scene === 'success')

function environment() {
  const nav = navigator as Navigator & { connection?: { saveData?: boolean }; deviceMemory?: number }
  const env = { reduced: reduced.value, saveData: nav.connection?.saveData === true, webgl: true, deviceMemory: nav.deviceMemory, cores: nav.hardwareConcurrency, size: props.size }
  if (!allow3D(env)) return env // no need to ask for a WebGL context
  try {
    const probe = document.createElement('canvas')
    const gl = probe.getContext('webgl2')
    env.webgl = !!gl
    gl?.getExtension('WEBGL_lose_context')?.loseContext() // browsers allow a handful of contexts per page: give it back
  } catch { env.webgl = false }
  return env
}
function palette(): TrikPalette {
  const css = getComputedStyle(document.documentElement)
  const v = (name: string) => css.getPropertyValue(`--trik-color-${name}`).trim()
  return {
    slab: v('3d-slab'), slabShade: v('3d-slab-shade'), tick1: v('3d-tick-1'), tick2: v('3d-tick-2'), lime: v('lime'), limeShade: v('3d-lime-shade'),
    parcelTop: v('3d-parcel-top'), parcelLit: v('3d-parcel-lit'), parcelShade: v('3d-parcel-shade'), ground: v('3d-ground'), ink: v('on-lime'),
  }
}
async function load() {
  if (handle || loading || cancelled || !canvas.value || !allow3D(environment())) return
  loading = true
  try {
    const { mountTrik3D } = await import('../utils/trik3d')
    if (cancelled || !canvas.value) return
    handle = mountTrik3D(canvas.value, { scene: props.scene, palette: palette(), size: props.size, still: props.still })
    handle.start()
    live.value = true
    sync()
  } catch {
    // no WebGL after all, or the chunk did not load: the flat drawing is already there
    live.value = false
  } finally {
    loading = false
  }
}
/** Back to the flat drawing, with everything freed. */
function unload() {
  live.value = false
  if (!handle) return
  handle.dispose()
  handle = null
  epoch.value++
}
/** Run only while it can be seen. */
function sync() {
  if (!handle) return
  if (visible.value && document.visibilityState === 'visible') handle.start()
  else handle.stop()
}
function schedule() {
  if (handle || loading || cancelled) return
  unschedule()
  const ric = (window as Window & { requestIdleCallback?: (cb: () => void, o?: { timeout: number }) => number }).requestIdleCallback
  idle = ric ? ric(() => void load(), { timeout: 2000 }) : window.setTimeout(() => void load(), 300)
}
function unschedule() {
  const cic = (window as Window & { cancelIdleCallback?: (id: number) => void }).cancelIdleCallback
  if (idle) (cic ?? window.clearTimeout)(idle)
  idle = 0
}
watch(visible, (on) => { if (on && !handle) schedule(); sync() })
// "reduce motion" turned on while it is moving, another scene or size, another theme (the ground's colour): draw again
const { theme } = useTheme()
watch([reduced, () => props.scene, () => props.size, () => props.still, theme], async () => {
  if (!handle) return
  unload()
  await nextTick()
  if (visible.value) schedule()
}, { flush: 'post' })
function onPointer(e: PointerEvent) {
  if (!handle || e.pointerType === 'touch' || !root.value) return
  const r = root.value.getBoundingClientRect()
  handle.pointer(((e.clientX - r.left) / r.width) * 2 - 1, ((e.clientY - r.top) / r.height) * 2 - 1)
}
onMounted(() => {
  document.addEventListener('visibilitychange', sync)
  if (visible.value) schedule()
})
onBeforeUnmount(() => {
  cancelled = true
  document.removeEventListener('visibilitychange', sync)
  unschedule()
  handle?.dispose()
  handle = null
})
</script>

<template>
  <span
    ref="root"
    class="relative inline-grid shrink-0 place-items-center"
    :style="{ inlineSize: `${size}px`, blockSize: `${size}px` }"
    :role="label ? 'img' : undefined"
    :aria-label="label"
    :aria-hidden="label ? undefined : 'true'"
    data-ui-trik3d
    :data-live="live || undefined"
    @pointermove="onPointer"
    @pointerleave="handle?.pointer(0, 0)"
  >
    <!-- the flat drawing: always there first, and the fallback -->
    <span class="grid place-items-center transition-opacity duration-base" :class="live ? 'opacity-0' : ''">
      <!-- the three ticks with depth (the landing's TrikMark3D): each stroke a few times, a hair apart, in its shade, then once on top. Under 40 px only the flat tile is clear -->
      <svg v-if="isMark && size >= 40" :width="size" :height="Math.round(size * 0.75)" viewBox="-8 -4 72 54" fill="none" stroke-linecap="round" stroke-linejoin="round" data-flat-mark>
        <g transform="rotate(-5 28 20)">
          <ellipse cx="31" cy="38.5" rx="24" ry="3.2" style="fill: var(--trik-color-3d-ground)" />
          <template v-for="(tick, i) in TICKS" :key="i">
            <path v-for="n in 10" :key="n" :d="tick.d" :transform="offset(i, n - 1)" stroke-width="7" :style="{ stroke: `var(--trik-color-${tick.side})` }" />
            <path :d="tick.d" :transform="offset(i, 9)" stroke-width="6" :style="{ stroke: `var(--trik-color-${tick.top})` }" />
          </template>
        </g>
      </svg>
      <BrandMark v-else-if="isMark" tone="tile" :size="Math.round(size * 0.62)" />
      <svg v-else :width="Math.round(size * 0.7)" :height="Math.round(size * 0.7)" viewBox="0 0 64 64" fill="none">
        <path d="M32 6 6 19v26l26 13 26-13V19z" style="fill: var(--trik-color-3d-parcel-lit)" />
        <path d="M32 6 6 19l26 13 26-13z" style="fill: var(--trik-color-3d-parcel-top)" />
        <path d="M32 32v26l26-13V19z" style="fill: var(--trik-color-3d-parcel-shade)" />
        <path d="m19 12.5 26 13v7l-6 3v-7l-26-13z" style="fill: var(--trik-color-3d-slab)" />
        <path d="m42 36 12-6v12l-12 6z" style="fill: var(--trik-color-lime)" />
        <path d="m45 40 2.5 2 4-6" style="stroke: var(--trik-color-on-lime)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
      </svg>
    </span>
    <!-- webglcontextlost: the browser took the context back (a phone that slept, too many of them): the flat drawing again -->
    <canvas :key="epoch" ref="canvas" class="pointer-events-none absolute inset-0 size-full transition-opacity duration-base" :class="live ? '' : 'opacity-0'" :width="size" :height="size" @webglcontextlost="$event.target === canvas && unload()" />
  </span>
</template>
