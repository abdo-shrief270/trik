import { nextTick, onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { placePopover, type PopoverSide } from '../utils/kit'

/**
 * Positions a floating panel (UiTooltip, UiHelp) next to its trigger with fixed coordinates, so it is never clipped
 * by a scrolling card or table, and keeps it in place while the page scrolls or resizes.
 */
/** `start` / `end` follow the reading direction; the rest are physical already. */
export function physicalSide(side: PopoverSide | 'start' | 'end', rtl: boolean): PopoverSide {
  if (side === 'start') return rtl ? 'right' : 'left'
  if (side === 'end') return rtl ? 'left' : 'right'
  return side
}

export function usePopover(trigger: Ref<HTMLElement | null>, panel: Ref<HTMLElement | null>, open: Ref<boolean>, side: () => PopoverSide | 'start' | 'end' = () => 'top') {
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
      physicalSide(side(), getComputedStyle(t).direction === 'rtl'),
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
