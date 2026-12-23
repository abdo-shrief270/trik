import { matchPreset, previousRange } from '../../ui/utils/daterange'
import { presetRange, rangeDays, rangeProblem, resolveRange, shiftDay, type DayRange, type RangePreset } from '../utils/reports'

/** The date picker's quick ranges that follow the calendar ("Last 7 days" is still the last 7 tomorrow). Any other choice is two fixed days. */
const FOLLOWS: Partial<Record<string, RangePreset>> = { today: 'today', last7: '7d', last30: '30d', thisMonth: 'month' }

/**
 * The period every report is asked for, shared by the report pages (pick "last 7 days" on the funnel and the costs
 * open on the same days). Days are the workspace's own (`useWorkspaceSettings().timeZone`), never the browser's.
 *
 * - `picked` is the model of UiDateRange. A range the API would refuse is not kept: longer than a year keeps its last
 *   366 days.
 * - `max`: the most days this report covers (the team and ads reports: 92). A longer shared period is shown by its last
 *   `max` days, and `shortened` says so.
 * - `before`: the same number of days just before, while "Compare: previous period" is on (else null).
 */
export function useReportRange(options: { max?: number } = {}) {
  const { timeZone } = useWorkspaceSettings()
  const state = useState<{ preset: RangePreset; from: string; to: string }>('report-range', () => ({ preset: '30d', from: '', to: '' }))
  const compare = useState<boolean>('report-compare', () => true)
  const today = computed(() => todayIn(timeZone.value))
  const problem = computed(() => (state.value.preset === 'custom' ? rangeProblem(state.value.from, state.value.to, today.value) : null))
  const full = ref<DayRange>(resolveRange(state.value, timeZone.value) ?? presetRange('30d', timeZone.value))
  watch([state, timeZone], () => {
    const next = resolveRange(state.value, timeZone.value)
    if (next && (next.from !== full.value.from || next.to !== full.value.to)) full.value = next
  }, { deep: true })
  const shortened = computed(() => options.max !== undefined && rangeDays(full.value) > options.max)
  const range = computed<DayRange>(() => (shortened.value ? { from: shiftDay(full.value.to, 1 - options.max!), to: full.value.to } : full.value))
  const before = computed<DayRange | null>(() => (compare.value ? previousRange(range.value) : null))
  const picked = computed<DayRange | null>({
    get: () => full.value,
    set: (v) => {
      if (!v) return
      const follows = FOLLOWS[matchPreset(v, today.value) ?? '']
      const from = rangeDays(v) > 366 ? shiftDay(v.to, -365) : v.from
      Object.assign(state.value, follows ? { preset: follows, from: '', to: '' } : { preset: 'custom', from, to: v.to })
    },
  })
  const last90 = () => Object.assign(state.value, { preset: '90d', from: '', to: '' })
  /** For `watch` and async-data keys. */
  const key = computed(() => `${range.value.from}:${range.value.to}`)
  const days = computed(() => rangeDays(range.value))
  return { state, range, before, compare, picked, last90, key, days, problem, shortened, today, timeZone }
}
