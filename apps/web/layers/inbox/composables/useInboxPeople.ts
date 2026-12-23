/**
 * The team, for the inbox: names for assignment, "sent by", mentions and the side panel's Team group. Needs
 * `workspace.members.view`; without it the list is empty and people are "a teammate". One request per workspace,
 * shared by every component that asks.
 */
export function useInboxPeople() {
  const session = useSessionStore()
  const { t } = useI18n()
  const { data: members } = useAsyncData(
    () => `members:${session.workspaceId}`,
    async () => {
      try {
        return (await call(useApi().GET('/workspace/members', { params: inWorkspace() }))).data ?? []
      } catch {
        return []
      }
    },
    { watch: [() => session.workspaceId], default: () => [], dedupe: 'defer' },
  )
  /** A teammate's name; "You" for the signed-in person; null when unknown. */
  const nameOf = (id?: string | null) => (id ? (id === session.user?.id ? t('inbox.youName') : members.value.find((m) => m.user_id === id)?.name ?? null) : null)
  return { members, nameOf }
}
