<script setup lang="ts">
import type { MarkHandle, MarkPalette } from '~/utils/mark3d'

/**
 * The three ticks with depth: the landing's hero (`tone="light"`) and closing band (`tone="indigo"`, where the third
 * tick is lime). The landing's twin of the kit's UiTrik3D (apps/web/layers/ui), with the same loading rules:
 *
 * - The flat layered drawing is in the server-rendered HTML at its final size: no layout shift, and it is what
 *   shows without JavaScript.
 * - WebGL loads after the page is usable (an idle moment), only once the drawing is visible, from its own chunk
 *   (`three` is never in the first bundle). It turns slowly and leans toward a mouse pointer, stops while it is off
 *   screen or the tab is hidden, caps the pixel ratio at 2, and frees everything on unmount.
 * - `still` is the flat drawing only: phones, where starting WebGL costs close to a second of main thread.
 * - The flat drawing stays with reduced motion, Save-Data, no WebGL, a small device, or when loading fails.
 *
 * Decorative (aria-hidden). Not mirrored in Arabic. `size` is the width; the drawing is 4:3.
 */
const props = withDefaults(defineProps<{ tone?: 'light' | 'indigo'; size?: number; still?: boolean; outline?: boolean }>(), { tone: 'light', size: 164, still: false, outline: false })

const height = computed(() => Math.round(props.size * 0.75))
const tones = {
  light: { top: ['3d-tick-2', '3d-tick-1', '3d-slab'], side: ['3d-tick-1', '3d-slab', '3d-slab-shade'], ground: '3d-ground', groundOpacity: 1 },
  indigo: { top: ['3d-tick-1', '3d-tick-2', 'lime'], side: ['3d-slab-shade', '3d-tick-1', '3d-lime-shade'], ground: '3d-slab-shade', groundOpacity: 0.55 },
} as const
const tone = computed(() => tones[props.tone])
const token = (name: string) => `var(--trik-color-${name})`

// The flat drawing: each stroke drawn 10 times, a hair apart, in its shade colour, then once on top in its lit one.
const STROKES = ['M3 19 L11 27 L27 9', 'M15 19 L23 27 L39 9', 'M27 19 L35 27 L51 9']
const LAYERS = Array.from({ length: 10 }, (_, n) => n)
const offset = (i: number, n: number) => `translate(${(2.3 * (2 - i) - 0.255 * n).toFixed(2)} ${(3.5 * (2 - i) - 0.389 * n).toFixed(2)})`

const root = ref<HTMLElement | null>(null)
const canvas = ref<HTMLCanvasElement | null>(null)
const live = ref(false)
const reduced = useReducedMotion()
const visible = ref(false)
useIntersectionObserver(root, ([e]) => (visible.value = !!e?.isIntersecting))
const dark = usePreferredDark()
let handle: MarkHandle | null = null
let idle = 0
let cancelled = false
let loading = false
const epoch = ref(0) // a WebGL canvas cannot be used again once its context was let go

function allowed() {
  const nav = navigator as Navigator & { connection?: { saveData?: boolean }; deviceMemory?: number }
  const env = { reduced: reduced.value, saveData: nav.connection?.saveData === true, webgl: true, deviceMemory: nav.deviceMemory, cores: nav.hardwareConcurrency, size: props.size, shortSide: Math.min(screen.width, screen.height) }
  if (props.outline || props.still || !allow3D(env)) return false
  try {
    const probe = document.createElement('canvas')
    const gl = probe.getContext('webgl2')
    env.webgl = !!gl
    gl?.getExtension('WEBGL_lose_context')?.loseContext() // browsers allow a handful of contexts per page: give it back
  } catch { env.webgl = false }
  return allow3D(env)
}
function palette(): MarkPalette {
  const css = getComputedStyle(document.documentElement)
  const v = (name: string) => css.getPropertyValue(`--trik-color-${name}`).trim()
  const t = tone.value
  return { top: [v(t.top[0]), v(t.top[1]), v(t.top[2])], side: [v(t.side[0]), v(t.side[1]), v(t.side[2])], ground: v(t.ground), groundOpacity: t.groundOpacity }
}
async function load() {
  if (handle || loading || cancelled || !canvas.value || !allowed()) return
  loading = true
  try {
    const { mountMark3D } = await import('~/utils/mark3d')
    if (cancelled || !canvas.value) return
    handle = mountMark3D(canvas.value, { palette: palette(), width: props.size, height: height.value })
    handle.start()
    live.value = true
    sync()
  } catch {
    live.value = false // no WebGL after all, or the chunk did not load: the flat drawing is already there
  } finally {
    loading = false
  }
}
function unload() {
  live.value = false
  if (!handle) return
  handle.dispose()
  handle = null
  epoch.value++
}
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
// reduced motion turned on, another size, another theme (the colours): draw again
watch([reduced, () => props.size, () => props.still, dark], async () => {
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
    class="relative block shrink-0"
    :style="{ inlineSize: `${size}px`, blockSize: `${height}px` }"
    aria-hidden="true"
    :data-live="live || undefined"
    @pointermove="onPointer"
    @pointerleave="handle?.pointer(0, 0)"
  >
    <svg :width="size" :height="height" viewBox="-8 -4 72 54" fill="none" stroke-linecap="round" stroke-linejoin="round" class="block transition-opacity duration-base" :class="live ? 'opacity-0' : ''">
      <g transform="rotate(-5 28 20)">
        <ellipse cx="31" cy="38.5" rx="24" ry="3.2" :style="{ fill: token(tone.ground), opacity: tone.groundOpacity }" />
        <template v-for="(d, i) in STROKES" :key="i">
          <template v-if="outline && i === 2">
            <!-- "not Trik'd": the third tick is only an outline -->
            <path :d="d" :transform="offset(i, 9)" stroke-width="7" style="stroke: var(--trik-surface-border-control)" />
            <path :d="d" :transform="offset(i, 9)" stroke-width="5" style="stroke: var(--trik-surface-card)" />
          </template>
          <template v-else>
            <path v-for="n in LAYERS" :key="n" :d="d" :transform="offset(i, n)" stroke-width="7" :style="{ stroke: token(tone.side[i]!) }" />
            <path :d="d" :transform="offset(i, 9)" stroke-width="6" :style="{ stroke: token(tone.top[i]!) }" />
          </template>
        </template>
      </g>
    </svg>
    <!-- webglcontextlost: the browser took the context back: the flat drawing again -->
    <canvas v-if="!outline && !still" :key="epoch" ref="canvas" class="pointer-events-none absolute inset-0 size-full transition-opacity duration-base" :class="live ? '' : 'opacity-0'" :width="size" :height="height" @webglcontextlost="$event.target === canvas && unload()" />
  </span>
</template>
