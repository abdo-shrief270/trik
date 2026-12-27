import type { WritableComputedRef } from 'vue'

const PRESETS = ['today', 'yesterday', 'last7'] as const

/**
 * A list's "Placed" filter as a field that always has one value: any time, today, yesterday, the last 7 days, and the
 * dates picked in a UiDateRange while they are none of those. The range stays the page's (`{ from, to }` in the address).
 */
export function usePlacedFilter(range: WritableComputedRef<DateRange | null>, today: () => string, title: () => string) {
  const { t, locale } = useI18n()
  const value = computed(() => (!range.value ? 'any' : matchPreset(range.value, today(), PRESETS) ?? 'dates'))
  const dates = computed(() => (range.value ? `${formatDate(range.value.from, locale.value, 'medium')} – ${formatDate(range.value.to, locale.value, 'medium')}` : ''))
  const field = computed<FilterField>(() => ({
    id: 'placed', title: title(), many: false, required: true,
    options: [
      { value: 'any', label: t('ui.dateRange.anyTime') },
      ...PRESETS.map((p) => ({ value: p, label: t(`ui.dateRange.presets.${p}`) })),
      ...(value.value === 'dates' ? [{ value: 'dates', label: dates.value }] : []),
    ],
  }))
  function press(v: string) {
    const preset = PRESETS.find((p) => p === v)
    if (v === 'any') range.value = null
    else if (preset) range.value = presetRange(preset, today())
  }
  return { field, value, press }
}
