import type { components } from '~/types/api'
import { ATTRIBUTE, fieldRule, needsValue, splitWait } from '../utils/automations'
import type { Condition, Step, Trigger } from '../utils/flow'

type Tag = components['schemas']['InboxTag']
type Member = { user_id: string; name: string }
type Attribute = components['schemas']['ContactAttributeDefinition']

/**
 * What an automation names by id (tags, teams, people, segments, custom fields), loaded once per workspace and only what
 * this member may see, and the sentences built from them: "After 2 hours", "If refusal risk…". An id that can't be read
 * (deleted, or not theirs to see) says "one that isn't here any more" instead of showing the id.
 */
export function useAutomationText() {
  const { t, locale } = useI18n()
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const { currency } = useWorkspaceSettings()
  const { teams, nameOf: teamName } = useTeams()
  const { segments, nameOf: segmentName } = useSegments()
  const quiet = async <T>(may: boolean, get: () => Promise<{ data?: T[] }>): Promise<T[]> => { try { return may ? (await get()).data ?? [] : [] } catch { return [] } }

  const { data: names } = useAsyncData(
    () => `automation-names:${session.workspaceId}`,
    async () => {
      if (!session.workspaceId) return { tags: [], people: [], fields: [] }
      const p = { params: inWorkspace() }
      const [tags, people, fields] = await Promise.all([
        quiet<Tag>(enabled('inbox') && can('inbox.conversations.view'), () => call(useApi().GET('/inbox/tags', p))),
        quiet<Member>(can('workspace.members.view'), () => call(useApi().GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 100 } } })) as Promise<{ data?: Member[] }>),
        quiet<Attribute>(can('contacts.contacts.view'), () => call(useApi().GET('/contacts/attributes', p))),
      ])
      return { tags, people, fields }
    },
    { watch: [() => session.workspaceId, () => can('inbox.conversations.view')], default: () => ({ tags: [] as Tag[], people: [] as Member[], fields: [] as Attribute[] }), dedupe: 'defer' },
  )
  const tags = computed(() => names.value.tags)
  const people = computed(() => names.value.people)
  const fields = computed(() => names.value.fields)
  const gone = () => t('automations.gone')
  const tagName = (id?: string | null) => tags.value.find((x) => x.id === id)?.name ?? gone()
  const personName = (id?: string | null) => (id ? people.value.find((x) => x.user_id === id)?.name ?? null : null)
  const fieldName = (key?: string) => fields.value.find((f) => f.key === key)?.label ?? key ?? ''
  const num = (n: number) => formatNumber(n, locale.value)

  function span(minutes: number): string {
    const w = splitWait(minutes)
    return t(`automations.span.${w.unit}`, { n: num(w.n) }, w.n)
  }
  function triggerTitle(tr: Pick<Trigger, 'type'> | null | undefined): string {
    return tr ? t(`automations.triggers.${tr.type}.title`) : t('automations.triggers.none')
  }
  function triggerDetail(tr: Trigger | null | undefined): string {
    switch (tr?.type) {
      case 'keyword': return tr.keywords?.length ? tr.keywords.join(t('automations.listJoin')) : t('automations.issues.keywords-missing')
      case 'cart_abandoned': return t('automations.after', { span: span(tr.after_minutes ?? 60) })
      case 'customer_inactive': return tr.days ? t('automations.triggers.customer_inactive.detail', { n: num(tr.days) }, tr.days) : ''
      case 'campaign_reply': return t('automations.triggers.campaign_reply.detail', { span: span((tr.within_hours ?? 72) * 60) })
      case 'contact_tagged': return tr.tag_id ? tagName(tr.tag_id) : t('automations.issues.tag-missing')
      case 'message_received': return tr.new_conversation_only ? t('automations.triggers.message_received.newOnly') : t('automations.triggers.message_received.detail')
      case undefined: return t('automations.triggers.noneHint')
      default: return t(`automations.triggers.${tr!.type}.detail`)
    }
  }
  function conditionText(c: Condition | null | undefined): string {
    if (!c) return t('automations.issues.condition')
    const rule = fieldRule(c.field)
    // "If the order's total…": a field's name starts the choice in a list, but sits inside a sentence here
    const inside = (x: string) => (locale.value === 'en' ? x.charAt(0).toLowerCase() + x.slice(1) : x)
    const field = c.field.startsWith(ATTRIBUTE) ? fieldName(c.field.slice(ATTRIBUTE.length)) : rule ? inside(t(`automations.fields.${c.field.replace('.', '_')}`)) : c.field
    if (!needsValue(c.op)) return t(`automations.sentence.${c.op}`, { field })
    const one = (v: unknown): string => {
      switch (rule?.kind) {
        case 'tag': return tagName(String(v))
        case 'segment': return segmentName(String(v)) ?? gone()
        case 'bool': return t(v ? 'automations.yes' : 'automations.no')
        case 'money': return formatMoney({ amount: Number(v), currency: currency.value }, locale.value)
        case 'int': return num(Number(v))
        case 'language': return t(`automations.values.language.${v}`)
        case 'tier': return t(`automations.values.tier.${v}`)
        case 'payment': return t(`automations.values.payment.${v}`)
        case 'status': return t(`order.status.${v}`)
        default: return String(v ?? '')
      }
    }
    if (rule?.kind === 'bool') return t(c.value ? `automations.facts.${c.field.replace('.', '_')}.yes` : `automations.facts.${c.field.replace('.', '_')}.no`)
    return t(`automations.sentence.${c.op}`, { field, value: Array.isArray(c.value) ? c.value.map(one).join(t('automations.listJoin')) : one(c.value) })
  }
  const bodyOf = (x: Step['text']) => (typeof x === 'string' ? x : (locale.value === 'en' ? x?.en || x?.ar : x?.ar || x?.en) ?? '')
  function stepTitle(s: Step): string {
    switch (s.type) {
      case 'send_template': return s.template?.name ? t('automations.steps.send_template.with', { name: s.template.name }) : t('automations.steps.send_template.title')
      case 'wait': return s.minutes ? t('automations.steps.wait.with', { span: span(s.minutes) }) : t('automations.steps.wait.title')
      case 'branch': return t('automations.steps.branch.with', { condition: conditionText(s.condition) })
      case 'tag': return s.tag_id ? t(`automations.steps.tag.${s.action === 'remove' ? 'remove' : 'add'}`, { tag: tagName(s.tag_id) }) : t('automations.steps.tag.title')
      case 'assign':
      case 'handoff': { const to = [personName(s.user_id), s.team_id ? teamName(s.team_id) ?? gone() : null].filter(Boolean).join(' · '); return to ? t(`automations.steps.${s.type}.with`, { to }) : t(`automations.steps.${s.type}.title`) }
      case 'set_field': return s.key ? t('automations.steps.set_field.with', { field: fieldName(s.key) }) : t('automations.steps.set_field.title')
      default: return t(`automations.steps.${s.type}.title`)
    }
  }
  function stepDetail(s: Step): string {
    switch (s.type) {
      case 'send_text':
      case 'create_note': return bodyOf(s.text)
      case 'send_template': return s.template?.language ? t('automations.steps.send_template.detail', { language: s.template.language.replace('_', '-') }) : ''
      case 'set_field': return typeof s.value === 'string' && s.value ? s.value : t('automations.steps.set_field.clear')
      case 'webhook': return s.url ?? ''
      case 'handoff': return s.note || t('automations.steps.handoff.body')
      case 'tag': case 'assign': case 'branch': case 'wait': return ''
      default: return t(`automations.steps.${s.type}.body`)
    }
  }
  return { tags, people, fields, teams, segments, span, triggerTitle, triggerDetail, conditionText, stepTitle, stepDetail, tagName, personName, num }
}
