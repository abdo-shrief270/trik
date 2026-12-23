/** Shows a long list a part at a time: `shown`, how many are `left`, and `more()`. Starts over when the list's source changes (`reset`). */
export function useMore<T>(rows: () => readonly T[], size = 20, reset?: () => unknown) {
  const limit = ref(size)
  if (reset) watch(reset, () => (limit.value = size))
  return { shown: computed(() => rows().slice(0, limit.value)), left: computed(() => Math.max(0, rows().length - limit.value)), more: () => (limit.value += Math.max(size, 20)) }
}
