import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'
import { overflowEdges } from '../utils/kit'

/**
 * For a horizontally scrolling strip (UiTabs, UiFilterChips): which physical edges still hide content, so the
 * `fade-edges` utility can fade them. Bind `edges` as `data-fade-left` / `data-fade-right`.
 */
export function useOverflowFade(el: Ref<HTMLElement | null>) {
  const edges = ref({ left: false, right: false })
  let observer: ResizeObserver | null = null

  function update() {
    const e = el.value
    if (!e) return
    edges.value = overflowEdges(e.scrollLeft, e.scrollWidth, e.clientWidth, getComputedStyle(e).direction === 'rtl')
  }

  onMounted(() => {
    const e = el.value
    if (!e) return
    e.addEventListener('scroll', update, { passive: true })
    if (typeof ResizeObserver !== 'undefined') {
      observer = new ResizeObserver(update)
      observer.observe(e)
    }
    update()
  })
  onBeforeUnmount(() => {
    el.value?.removeEventListener('scroll', update)
    observer?.disconnect()
  })

  return { edges, update }
}
