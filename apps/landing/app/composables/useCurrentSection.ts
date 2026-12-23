/**
 * The id of the section being read: the last element matching `selector` inside `root` that has reached the top of
 * the reading area (under the sticky header). For the contents list of a legal page or a guide.
 */
export function useCurrentSection(root: Readonly<Ref<HTMLElement | null>>, selector: string, first: string) {
  const current = ref(first)
  function mark() {
    const passed = [...(root.value?.querySelectorAll<HTMLElement>(selector) ?? [])].filter((el) => el.getBoundingClientRect().top <= 120)
    current.value = passed.at(-1)?.id ?? first
  }
  useEventListener('scroll', useThrottleFn(mark, 100, true), { passive: true })
  onMounted(mark)
  return current
}
