import { inject, unref, type InjectionKey, type Ref } from 'vue'
import { whenOf, sentenceStart } from '../utils/when'

/**
 * Whose clock times are written on. The app provides it (the seller app: the workspace's time zone,
 * `app/plugins/clock.ts`); without it, Cairo, which is what Trik HQ works on.
 */
export const UI_TIME_ZONE: InjectionKey<() => Ref<string> | string> = Symbol('ui-time-zone')

/**
 * `when(iso)`: "today 21:04", "tomorrow 13:04", "Tue 13:04", and only the date beyond a week, in the shop's time zone.
 * `when(iso, true)` keeps the time beyond a week too (a timeline, where the hour is the fact). Empty stays empty.
 * `when.cell(iso)`: the same at the start of a cell or a line, with a capital in English ("Today 21:04").
 */
export function useWhen() {
  const { t, locale } = useI18n()
  const zone = inject(UI_TIME_ZONE, () => 'Africa/Cairo', false)()
  const when = (iso: string | null | undefined, exact = false): string => {
    const w = whenOf(iso, locale.value, unref(zone))
    if (!w) return ''
    if (w.day === 'date' && !exact) return w.date
    return t(`ui.when.${w.day === 'date' || w.day === 'weekday' ? 'on' : w.day}`, { day: w.date, time: w.time })
  }
  return Object.assign(when, { cell: (iso: string | null | undefined, exact = false) => sentenceStart(when(iso, exact)) })
}
