import { whenOf } from '../utils/when'

/**
 * `when(iso)`: "today 21:04", "tomorrow 13:04", "Tue 13:04", and only the date beyond a week, in the shop's time zone.
 * `when(iso, true)` keeps the time beyond a week too (a timeline, where the hour is the fact). Empty stays empty.
 */
export function useWhen() {
  const { t, locale } = useI18n()
  const { timeZone } = useWorkspaceSettings()
  return (iso: string | null | undefined, exact = false): string => {
    const w = whenOf(iso, locale.value, timeZone.value)
    if (!w) return ''
    if (w.day === 'date' && !exact) return w.date
    return t(`orders.when.${w.day === 'date' || w.day === 'weekday' ? 'on' : w.day}`, { day: w.date, time: w.time })
  }
}
