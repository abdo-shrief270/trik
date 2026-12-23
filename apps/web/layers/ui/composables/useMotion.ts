import { onBeforeUnmount, onMounted, onScopeDispose, ref, watch, type Ref } from 'vue'
import { CONFIRM_TIMELINE, confirmPhase, countUpValue, MOTION, tiltAngles, type ConfirmPhase } from '../utils/motion'
import { useMediaQuery } from './useMediaQuery'

/**
 * The motion composables of the kit, shared by the seller app and Trik HQ (the landing site has its own GSAP ones).
 * Every one of them does nothing with `prefers-reduced-motion: reduce`: the end state is the element's own style.
 */

/** Does the person ask for less motion? Reactive. */
export function useReducedMotion(): Readonly<Ref<boolean>> {
  return useMediaQuery('(prefers-reduced-motion: reduce)', false)
}

/**
 * A number that counts up once, when its first value arrives, and never again: a later change (a poll, a realtime
 * event) is shown at once. Returns the number to print (format it with `formatNumber`).
 *
 *   const shown = useCountUp(() => stats.value?.waiting ?? null)
 */
export function useCountUp(source: () => number | null | undefined, options: { duration?: number } = {}): Readonly<Ref<number | null>> {
  const shown = ref<number | null>(null)
  const reduced = useReducedMotion()
  let frame = 0
  let counted = false
  const stop = () => { if (frame) cancelAnimationFrame(frame); frame = 0 }
  watch(source, (to) => {
    stop()
    if (to === null || to === undefined) { shown.value = null; return }
    if (counted || reduced.value || typeof requestAnimationFrame !== 'function' || to === 0) { counted = true; shown.value = to; return }
    counted = true
    const duration = options.duration ?? MOTION.draw
    const began = performance.now()
    const tick = (now: number) => {
      const progress = Math.min(1, (now - began) / duration)
      shown.value = countUpValue(0, to, progress)
      frame = progress < 1 ? requestAnimationFrame(tick) : 0
    }
    shown.value = 0
    frame = requestAnimationFrame(tick)
  }, { immediate: true })
  onScopeDispose(stop)
  return shown
}

/**
 * Tilts a card up to `max` degrees toward a mouse pointer (home, onboarding and landing cards; never tables or
 * chat). Add the class `ui-tilt` to the element; this sets `--tilt-x` / `--tilt-y` on it. Touch, pen-less devices
 * and reduced motion: nothing happens.
 *
 *   const card = ref<HTMLElement | null>(null)
 *   useTilt(card)
 */
export function useTilt(el: Ref<HTMLElement | null>, options: { max?: number } = {}) {
  const reduced = useReducedMotion()
  const fine = useMediaQuery('(hover: hover) and (pointer: fine)', false)
  function move(e: PointerEvent) {
    const target = el.value
    if (!target || reduced.value || !fine.value || e.pointerType === 'touch') return
    const { x, y } = tiltAngles({ x: e.clientX, y: e.clientY }, target.getBoundingClientRect(), options.max ?? 4)
    target.style.setProperty('--tilt-x', `${x}deg`)
    target.style.setProperty('--tilt-y', `${y}deg`)
  }
  function leave() {
    el.value?.style.removeProperty('--tilt-x')
    el.value?.style.removeProperty('--tilt-y')
  }
  let bound: HTMLElement | null = null
  function bind(target: HTMLElement | null) {
    bound?.removeEventListener('pointermove', move)
    bound?.removeEventListener('pointerleave', leave)
    bound = target
    bound?.addEventListener('pointermove', move)
    bound?.addEventListener('pointerleave', leave)
  }
  onMounted(() => bind(el.value))
  watch(el, bind)
  onBeforeUnmount(() => bind(null))
}

/** Is the element on screen? `once`: stays true after the first time (charts draw once). No observer: true. */
export function useInView(el: Ref<Element | null>, options: { once?: boolean; margin?: string } = {}): Readonly<Ref<boolean>> {
  const seen = ref(false)
  let observer: IntersectionObserver | undefined
  onMounted(() => {
    if (!el.value || typeof IntersectionObserver !== 'function') { seen.value = true; return }
    observer = new IntersectionObserver((entries) => {
      const visible = entries.some((e) => e.isIntersecting)
      if (visible) seen.value = true
      else if (!options.once) seen.value = false
      if (visible && options.once) observer?.disconnect()
    }, { rootMargin: options.margin ?? '0px' })
    observer.observe(el.value)
  })
  onBeforeUnmount(() => observer?.disconnect())
  return seen
}

/**
 * Show a skeleton only when loading lasts longer than 300 ms, so a fast answer never flashes grey (M1).
 *
 *   const waiting = useDelayedLoading(() => status.value === 'pending')
 */
export function useDelayedLoading(loading: () => boolean, delay = 300): Readonly<Ref<boolean>> {
  const shown = ref(false)
  let timer: ReturnType<typeof setTimeout> | undefined
  watch(loading, (on) => {
    clearTimeout(timer)
    if (!on) { shown.value = false; return }
    timer = setTimeout(() => (shown.value = true), delay)
  }, { immediate: true })
  onScopeDispose(() => clearTimeout(timer))
  return shown
}

/**
 * The confirm signature (M6), as a state the row follows. `play()` at the press: the click acts at once (send the
 * request yourself, do not wait for this). `phase` goes drawing → held → leaving → done; collapse the row on
 * `leaving`, remove it on `done`. `hold(true)` while the pointer is over the row keeps it open. `undo()` during the
 * hold, or `fail()` when the server says no, returns to `idle`.
 *
 *   const trikd = useTrikd({ onDone: () => remove(order.id) })
 *   <UiTrikChip :playing="trikd.phase.value !== 'idle'" />
 */
export function useTrikd(options: { onDone?: () => void; stay?: boolean } = {}) {
  const phase = ref<ConfirmPhase>('idle')
  const reduced = useReducedMotion()
  let timers: ReturnType<typeof setTimeout>[] = []
  let holding = false
  let due = false
  const clear = () => { timers.forEach(clearTimeout); timers = [] }
  function leave() {
    if (options.stay) return
    if (holding) { due = true; return }
    phase.value = reduced.value ? 'done' : 'leaving'
    if (reduced.value) { options.onDone?.(); return }
    timers.push(setTimeout(() => { phase.value = 'done'; options.onDone?.() }, CONFIRM_TIMELINE.done - CONFIRM_TIMELINE.collapse))
  }
  function play() {
    clear()
    due = false
    phase.value = confirmPhase(0, reduced.value)
    if (!reduced.value) timers.push(setTimeout(() => (phase.value = 'held'), CONFIRM_TIMELINE.settled))
    timers.push(setTimeout(leave, CONFIRM_TIMELINE.collapse))
  }
  function reset() { clear(); due = false; phase.value = 'idle' }
  function hold(on: boolean) {
    holding = on
    if (!on && due) { due = false; leave() }
  }
  onScopeDispose(clear)
  return { phase, play, undo: reset, fail: reset, hold }
}

/**
 * The page-change motion: restarts the `ui-page-in` animation on the layout's page container whenever `key`
 * changes (the route's path), so only the page moves and the shell stays still. A click acts at once: the new
 * page is already there, the motion follows it.
 *
 *   const main = ref<HTMLElement | null>(null)
 *   usePageMotion(main, () => route.path)
 */
export function usePageMotion(el: Ref<HTMLElement | null>, key: () => string) {
  watch(key, () => {
    const target = el.value
    if (!target) return
    target.classList.remove('ui-page-in')
    void target.offsetWidth // restart the animation
    target.classList.add('ui-page-in')
  }, { flush: 'post' })
}
