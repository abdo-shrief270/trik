import type { components } from '~/types/api'

type Tag = components['schemas']['InboxTag']
type Member = components['schemas']['Member']
type Field = components['schemas']['ContactAttributeDefinition']
type Template = components['schemas']['Template']

/**
 * What a step can name: tags, teams, people, WhatsApp numbers, a number's approved templates, custom fields. Each
 * list comes from its own endpoint and needs its own permission; one the member may not read stays empty, and the
 * form then shows the saved id as it is and says who can choose (the API checks every reference on publish anyway).
 */
export function useAutomationRefs() {
  const session = useSessionStore()
  const tags = useState<Tag[]>('automation-ref-tags', () => [])
  const members = useState<Member[]>('automation-ref-members', () => [])
  const fields = useState<Field[]>('automation-ref-fields', () => [])
  const templates = useState<Record<string, Template[]>>('automation-ref-templates', () => ({}))
  const owner = useState<string | null>('automation-ref-ws', () => null)
  const { teams } = useTeams()
  const { numbers } = useWhatsAppNumbers()

  async function quiet<T>(load: () => Promise<T[]>): Promise<T[]> {
    try { return await load() } catch { return [] }
  }
  async function load() {
    const workspace = session.workspaceId
    if (!workspace || owner.value === workspace) return
    owner.value = workspace
    templates.value = {}
    const api = useApi()
    const [t, m, f] = await Promise.all([
      quiet(async () => (await call(api.GET('/inbox/tags', { params: inWorkspace() }))).data ?? []),
      quiet(async () => (await call(api.GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 100 } } }))).data ?? []),
      quiet(async () => (await call(api.GET('/contacts/attributes', { params: inWorkspace() }))).data ?? []),
    ])
    if (workspace !== session.workspaceId) return
    tags.value = t
    members.value = m
    fields.value = f
  }
  /** The templates of a number (asked once per number). */
  async function loadTemplates(number: string) {
    if (!number || templates.value[number]) return
    const workspace = session.workspaceId
    const list = await quiet(async () => (await call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number } } }))).data ?? [])
    if (workspace === session.workspaceId) templates.value = { ...templates.value, [number]: list }
  }
  /** The number a template step reads its templates from: the step's own, else the workspace's first. */
  const numberFor = (id?: string | null) => id || numbers.value[0]?.id || ''

  const tagName = (id?: string | null) => (id ? tags.value.find((t) => t.id === id)?.name ?? null : null)
  const memberName = (id?: string | null) => (id ? members.value.find((m) => m.user_id === id)?.name ?? null : null)
  const teamName = (id?: string | null) => (id ? teams.value.find((t) => t.id === id)?.name ?? null : null)
  const fieldLabel = (key?: string | null) => (key ? fields.value.find((f) => f.key === key)?.label ?? null : null)
  return { tags, members, fields, teams, numbers, templates, load, loadTemplates, numberFor, tagName, memberName, teamName, fieldLabel }
}
