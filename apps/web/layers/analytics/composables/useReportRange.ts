import { presetRange, rangeProblem, resolveRange, type DayRange, type RangePreset } from '../utils/reports'

/**
 * The period every report is asked for, shared by the report pages (pick "last 7 days" on the funnel and the costs
 * open on the same days). Days are the workspace's own (`useWorkspaceSettings().timeZone`), never the browser's.
 * A custom range that is not valid yet keeps the last good one on screen (`range`) and says why (`problem`).
 */
export function useReportRange() {
  const { timeZone } = useWorkspaceSettings()
  const state = useState<{ preset: RangePreset; from: string; to: string }>('report-range', () => ({ preset: '30d', from: '', to: '' }))
  const today = computed(() => todayIn(timeZone.value))
  const problem = computed(() => (state.value.preset === 'custom' ? rangeProblem(state.value.from, state.value.to, today.value) : null))
  const range = ref<DayRange>(resolveRange(state.value, timeZone.value) ?? presetRange('30d', timeZone.value))
  watch([state, timeZone], () => {
    const next = resolveRange(state.value, timeZone.value)
    if (next && (next.from !== range.value.from || next.to !== range.value.to)) range.value = next
  }, { deep: true })
  /** For `watch` and async-data keys. */
  const key = computed(() => `${range.value.from}:${range.value.to}`)
  return { state, range, key, problem, today, timeZone }
}
