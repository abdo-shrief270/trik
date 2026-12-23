const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

/**
 * Who did it, in words. Most answers carry a staff email (the part before the @ is shown); a feature's changes and the
 * credit ledger carry a staff id: one's own name, or a name from the staff list for those who may open it (read once),
 * or "Someone on the Trik team". An id is never shown as if it were a name.
 */
export function useStaffNames() {
  const { t } = useI18n()
  const session = useAdminSession()
  const names = useState<Record<string, string>>('hq-staff-names', () => ({}))
  const asked = useState('hq-staff-names-asked', () => false)
  async function load(who?: string | null) {
    if (asked.value || !who || !UUID.test(who) || who === session.staff.value?.id || !session.can('platform.staff.view')) return
    asked.value = true
    try {
      names.value = Object.fromEntries((await adminCall(() => useAdminApi().GET('/admin/staff'))).data.map((s) => [s.user_id, s.name ?? s.email?.split('@')[0] ?? '']).filter(([, n]) => n))
    } catch { /* "someone" is said instead */ }
  }
  function name(who?: string | null): string {
    if (!who || who === 'system') return t('users.sec.system')
    if (!UUID.test(who)) return who.split('@')[0]!
    return (who === session.staff.value?.id ? session.staff.value?.name : names.value[who]) || t('staff.someone')
  }
  return { name, load }
}
