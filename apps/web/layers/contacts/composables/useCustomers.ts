import type { AttributeDefinition, ContactProfile } from '../utils/customers'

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

/**
 * Block, unblock, flag and unflag a customer (#72, #79). Each answers the new profile; `busy` names the action
 * running. A failure is shown as a toast and answers null.
 */
export function useContactActions(id: () => string | null | undefined) {
  const { t } = useI18n()
  const toast = useToast()
  const busy = ref<'block' | 'unblock' | 'flag' | 'unflag' | null>(null)

  async function run(action: NonNullable<typeof busy.value>, request: (contact: string) => Promise<{ data: ContactProfile }>, done: string): Promise<ContactProfile | null> {
    const contact = id()
    if (!contact || busy.value) return null
    busy.value = action
    try {
      const profile = (await request(contact)).data
      toast.success(t(done))
      return profile
    } catch (e) {
      toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
      return null
    } finally {
      busy.value = null
    }
  }
  const path = (contact: string) => ({ ...inWorkspace(), path: { contact } })
  return {
    busy,
    block: (reason: string) => run('block', (c) => call(useApi().PUT('/contacts/{contact}/block', { params: path(c), body: { reason: reason.trim() || null } })), 'customers.block.done'),
    unblock: () => run('unblock', (c) => call(useApi().DELETE('/contacts/{contact}/block', { params: path(c) })), 'customers.block.undone'),
    flag: (reason: string) => run('flag', (c) => call(useApi().PUT('/contacts/{contact}/flag', { params: path(c), body: { reason: reason.trim() } })), 'customers.flag.done'),
    unflag: () => run('unflag', (c) => call(useApi().DELETE('/contacts/{contact}/flag', { params: path(c) })), 'customers.flag.undone'),
  }
}
