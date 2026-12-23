/** Dates as HQ shows them: Cairo time, Western digits, "Today, 10:41". `–` for none. */
export function useWhen() {
  const { t, locale } = useI18n()
  return {
    /** "Today, 10:41" / "21 Dec, 14:20" */
    when: (iso?: string | null) => whenText(iso, locale.value, { today: t('when.today'), yesterday: t('when.yesterday') }),
    /** "12 minutes ago" */
    ago: (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–'),
    /** "21 Dec 2026" */
    day: (iso?: string | null, style: 'short' | 'medium' | 'long' = 'medium') => (iso ? formatDate(iso, locale.value, style, HQ_ZONE) : '–'),
    /** "10:41" */
    clock: (iso?: string | null) => (iso ? formatTime(iso, locale.value, HQ_ZONE) : '–'),
    num: (n?: number | null) => formatNumber(n ?? 0, locale.value),
    /** "1 workspace", "12 workspaces"; Arabic has its own forms for 1, 2, 3 to 10 and the rest (`count.*`) */
    count: (what: 'workspaces' | 'numbers' | 'stores' | 'features' | 'attempts' | 'messages' | 'reminders', n?: number | null) => t(`count.${what}.${pluralForm(n ?? 0, locale.value)}`, { n: formatNumber(n ?? 0, locale.value) }),
  }
}

/** Is the window wide enough for the end panel to be a column (1200 px)? Below it a page draws those cards inline. */
export function useDesk() {
  return useMediaQuery(FRAME_QUERY.desk)
}
