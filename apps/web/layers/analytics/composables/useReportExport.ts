import { exportFilename, type DayRange } from '../utils/reports'

type ExportReport = 'dashboard' | 'funnel' | 'agents' | 'campaigns' | 'costs'

/** Downloads a report as a spreadsheet (GET /analytics/exports/{report}: CSV, UTF-8 with a BOM so Excel reads Arabic). */
export function useReportExport() {
  const { t } = useI18n()
  const toast = useToast()
  const { timeZone } = useWorkspaceSettings()
  const exporting = ref(false)
  async function download(report: ExportReport, range: DayRange | null, extra: { by?: 'source' | 'governorate' | 'courier' | 'agent' | 'branch'; source?: string } = {}) {
    if (exporting.value) return
    exporting.value = true
    try {
      const query = { ...(range ?? {}), ...Object.fromEntries(Object.entries(extra).filter(([, v]) => !!v)) }
      const file = await call(useApi().GET('/analytics/exports/{report}', { params: { ...inWorkspace(), path: { report }, query }, parseAs: 'blob' }))
      const url = URL.createObjectURL(file as Blob)
      const a = Object.assign(document.createElement('a'), { href: url, download: exportFilename(report, range, todayIn(timeZone.value)) })
      document.body.appendChild(a)
      a.click()
      a.remove()
      URL.revokeObjectURL(url)
    } catch (e) {
      toast.error(e instanceof ApiError ? t(e.status === 429 ? 'reports.exportBusy' : problemMessageKey(e.problem)) : t('errors.generic'))
    } finally {
      exporting.value = false
    }
  }
  return { exporting, download }
}
