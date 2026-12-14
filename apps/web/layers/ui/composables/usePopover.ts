import { nextTick, onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { placePopover } from '../utils/kit'

/**
 * Positions a floating panel (UiTooltip, UiHelp) next to its trigger with fixed coordinates, so it is never clipped
 * by a scrolling card or table, and keeps it in place while the page scrolls or resizes.
 */
export function usePopover(trigger: Ref<HTMLElement | null>, panel: Ref<HTMLElement | null>, open: Ref<boolean>, side: () => 'top' | 'bottom' = () => 'top') {
  const style = ref<{ top: string; left: string }>({ top: '0px', left: '0px' })

  function place() {
    const t = trigger.value
    const p = panel.value
    if (!t || !p) return
    const r = t.getBoundingClientRect()
    const at = placePopover(
      { top: r.top, left: r.left, width: r.width, height: r.height },
      { width: p.offsetWidth, height: p.offsetHeight },
      { width: document.documentElement.clientWidth, height: window.innerHeight },
      side(),
    )
    style.value = { top: `${at.top}px`, left: `${at.left}px` }
  }

  function listen(on: boolean) {
    const method = on ? 'addEventListener' : 'removeEventListener'
    window[method]('scroll', place, true)
    window[method]('resize', place)
  }

  watch(open, async (v) => {
    listen(v)
    if (v) {
      await nextTick()
      place()
    }
  })
  onBeforeUnmount(() => listen(false))

  return { style, place }
}
