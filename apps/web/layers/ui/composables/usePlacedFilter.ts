/**
 * A list's "Placed" filter as a field that always has one value: any time, today, yesterday, the last 7 days, and the dates
 * picked in a UiDateRange while they are none of those. The first three move with the calendar (`placed` in the address and in a
 * saved view); picked dates stay those dates. The state stays the page's:
 *
 *   const placed = usePlacedFilter({ get: () => filters.value, set: setFilters, today: () => today.value, title: () => t('…') })
 *   <UiDateRange v-model="placed.range.value" … />
 */
export function usePlacedFilter(state: { get: () => PlacedDays; set: (days: PlacedDays) => void; today: () => string; title: () => string }) {
  const { t, locale } = useI18n()
  const range = computed<DateRange | null>({
    get: () => placedRange(state.get(), state.today()),
    set: (r) => state.set(placedDays(r, state.today())),
  })
  /** The days as they are saved and shown: a link from before with today's two dates is "Today" too. */
  const days = computed(() => placedDays(range.value, state.today()))
  const value = computed(() => (!range.value ? 'any' : days.value.placed ?? 'dates'))
  const words = (r: DateRange) => `${formatDate(r.from, locale.value, 'medium')} – ${formatDate(r.to, locale.value, 'medium')}`
  const label = (p: PlacedName) => t(`ui.dateRange.presets.${p === 'last_7_days' ? 'last7' : p}`)
  const field = computed<FilterField>(() => ({
    id: 'placed', title: state.title(), many: false, required: true,
    options: [
      { value: 'any', label: t('ui.dateRange.anyTime') },
      ...PLACED.map((p) => ({ value: p, label: label(p) })),
      ...(range.value && value.value === 'dates' ? [{ value: 'dates', label: words(range.value) }] : []),
    ],
  }))
  function press(v: string) {
    if (v === 'any') state.set({ placed: null, from: null, to: null })
    else if (isPlaced(v)) state.set({ placed: v, from: null, to: null })
  }
  /** Any days in words: "Today", or the dates. */
  const describe = (p: PlacedDays): string => {
    if (p.placed) return label(p.placed)
    const r = placedRange(p, state.today())
    return r ? words(r) : ''
  }
  return { field, value, press, range, days, describe }
}
