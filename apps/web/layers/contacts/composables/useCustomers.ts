import type { AttributeDefinition } from '../utils/customers'

/**
 * The workspace's custom fields (GET /contacts/attributes, #73), kept for the session: the profile form, the import's
 * mapping and the settings page read the same list. `[]` where the contacts feature is off (404) or it can't be read.
 */
export function useContactAttributes() {
  const session = useSessionStore()
  const defs = useState<AttributeDefinition[]>('contacts:attributes', () => [])
  const owner = useState<string | null>('contacts:attributes:ws', () => null)
  const failed = ref<ApiError | null>(null)

  async function reload() {
    const ws = session.workspaceId
    failed.value = null
    try {
      const data = (await call(useApi().GET('/contacts/attributes', { params: inWorkspace() }))).data ?? []
      if (session.workspaceId !== ws) return
      defs.value = data
      owner.value = ws
    } catch (e) {
      if (owner.value !== ws) defs.value = []
      failed.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    }
  }
  return { defs, failed, reload, set: (list: AttributeDefinition[]) => { defs.value = list; owner.value = session.workspaceId } }
}
