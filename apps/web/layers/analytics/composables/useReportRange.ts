import { matchPreset, previousRange } from '../../ui/utils/daterange'
import { presetRange, rangeDays, rangeFromQuery, rangeProblem, rangeQuery, resolveRange, shiftDay, wholeDays, type DayRange, type RangePreset } from '../utils/reports'

type DashboardPeriod = 'today' | '7d' | '30d'
const isDashboardPeriod = (p: RangePreset): p is DashboardPeriod => p === 'today' || p === '7d' || p === '30d'

/** The date picker's quick ranges that follow the calendar ("Last 7 days" is still the last 7 tomorrow). Any other choice is two fixed days. */
const FOLLOWS: Partial<Record<string, RangePreset>> = { today: 'today', last7: '7d', last30: '30d', last90: '90d', thisMonth: 'month' }

/**
 * The period every report is asked for, shared by the report pages (pick "last 7 days" on the funnel and the costs
 * open on the same days). Days are the workspace's own (`useWorkspaceSettings().timeZone`), never the browser's.
 *
 * - `picked` is the model of UiDateRange. A range the API would refuse is not kept: longer than a year keeps its last
 *   366 days.
 * - `max`: the most days this report covers (the team and ads reports: 92). A longer shared period is shown by its last
 *   `max` days, and `shortened` says so.
 * - `before`: the days just before to compare with, while "Compare: previous period" is on (else null): as many as `whole` has.
 * - `whole`: the days of the period that are over. Today isn't: an amount of the period is compared without it (six full
 *   days with the six before), never a morning with a whole day. Null when the period is today alone: nothing to compare.
 * - A change is kept in the address (`?period=7d`, or `?from=…&to=…`), so a reload, a link or "back" opens the same days.
 */
export function useReportRange(options: { max?: number } = {}) {
  const { timeZone } = useWorkspaceSettings()
  const route = useRoute()
  const router = useRouter()
  const state = useState<{ preset: RangePreset; from: string; to: string }>('report-range', () => ({ preset: '30d', from: '', to: '' }))
  const compare = useState<boolean>('report-compare', () => true)
  // the overview has three ready periods only: it follows a choice made anywhere when it is one of them
  const dashboard = useState<DashboardPeriod>('report-dashboard-period', () => '7d')
  const apply = (next: { preset: RangePreset; from: string; to: string }) => {
    Object.assign(state.value, next)
    if (isDashboardPeriod(next.preset)) dashboard.value = next.preset
  }
  const asked = rangeFromQuery(route.query)
  if (asked && (asked.preset !== state.value.preset || asked.from !== state.value.from || asked.to !== state.value.to)) apply(asked)
  const today = computed(() => todayIn(timeZone.value))
  const problem = computed(() => (state.value.preset === 'custom' ? rangeProblem(state.value.from, state.value.to, today.value) : null))
  const full = ref<DayRange>(resolveRange(state.value, timeZone.value) ?? presetRange('30d', timeZone.value))
  watch([state, timeZone], () => {
    const next = resolveRange(state.value, timeZone.value)
    if (next && (next.from !== full.value.from || next.to !== full.value.to)) full.value = next
  }, { deep: true })
  const shortened = computed(() => options.max !== undefined && rangeDays(full.value) > options.max)
  const range = computed<DayRange>(() => (shortened.value ? { from: shiftDay(full.value.to, 1 - options.max!), to: full.value.to } : full.value))
  const whole = computed(() => wholeDays(range.value, today.value))
  const before = computed<DayRange | null>(() => (compare.value && whole.value ? previousRange(whole.value) : null))
  function choose(next: { preset: RangePreset; from: string; to: string }) {
    apply(next)
    void router.replace({ query: { ...route.query, ...rangeQuery(next) } })
  }
  const picked = computed<DayRange | null>({
    get: () => full.value,
    set: (v) => {
      if (!v) return
      const follows = FOLLOWS[matchPreset(v, today.value) ?? '']
      const from = rangeDays(v) > 366 ? shiftDay(v.to, -365) : v.from
      choose(follows ? { preset: follows, from: '', to: '' } : { preset: 'custom', from, to: v.to })
    },
  })
  const last90 = () => choose({ preset: '90d', from: '', to: '' })
  /** For `watch` and async-data keys. */
  const key = computed(() => `${range.value.from}:${range.value.to}`)
  const days = computed(() => rangeDays(range.value))
  return { state, dashboard, choose, range, whole, before, compare, picked, last90, key, days, problem, shortened, today, timeZone }
}
