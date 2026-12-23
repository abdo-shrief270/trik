/** The settings groups this member may open in this workspace (permissions, features and their states, organisation). */
export function useSettingsNav() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled, view, isNew } = useFeatures()
  // The organisation page: only for someone in the people list of this workspace's organisation.
  const inOrganisation = computed(() => session.organizations.some((o) => o.id && o.id === session.workspace?.organization_id))
  return computed(() => settingsNav(can, enabled, inOrganisation.value, (f) => ({ view: view(f), isNew: isNew(f) })))
}
