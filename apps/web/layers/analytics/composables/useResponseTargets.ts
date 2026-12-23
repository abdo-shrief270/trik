/**
 * Does the team have a response-time target (Settings › Team and hours)? Without one nobody can be late: "0 answered late" would
 * praise a team nothing was measured for. Null while it is not known, or for someone who may not read the rules.
 */
export function useResponseTargets() {
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const rules = useReportExtra('response-targets', () => can('workspace.teams.view') && enabled('inbox'), () => useApi().GET('/team/rules', { params: inWorkspace() }))
  const targets = computed(() => rules.data.value?.data.response_targets ?? null)
  const hasTarget = computed(() => (targets.value ? targets.value.first_response_minutes != null || targets.value.next_response_minutes != null : null))
  /** How a count of late answers is written: "–" where none could be counted. */
  const lateCount = (n: number): number | null => (n === 0 && hasTarget.value === false ? null : n)
  return { targets, hasTarget, lateCount }
}
