import { conditionEditable, conditionField, conditionSpec, excerpt, isTriggerType, splitWait, stepText, type Condition, type Definition, type Step } from '../utils/automations'

/**
 * How a trigger, a condition and a step read on a card, in the reader's language: "Wait 2 hours", "If orders ≥ 3",
 * "Add the tag «VIP»". Names of tags, teams, people and custom fields come from useAutomationRefs (an id the member
 * cannot resolve reads as "a tag", never as a raw id).
 */
export function useAutomationText() {
  const { t, locale } = useI18n()
  const refs = useAutomationRefs()
  const n = (v: number) => formatNumber(v, locale.value)

  /** "2 hours", "1 day", "45 minutes". */
  function wait(minutes: number | null | undefined): string {
    const { amount, unit } = splitWait(minutes)
    return t(`automations.units.${unit}.${pluralForm(amount, locale.value)}`, { n: n(amount) })
  }

  function triggerTitle(type: string | null | undefined): string {
    return isTriggerType(type) ? t(`automations.trigger.${type}.title`) : t('automations.trigger.none.title')
  }
  /** The second line of the trigger card: what narrows it. */
  function triggerDetail(trigger: Definition['trigger'] | undefined): string {
    if (!trigger?.type || !isTriggerType(trigger.type)) return t('automations.trigger.none.hint')
    switch (trigger.type) {
      case 'keyword': {
        const words = trigger.keywords ?? []
        return words.length ? t('automations.trigger.keyword.detail', { words: excerpt(words.join(t('automations.listJoin')), 70), match: t(`automations.match.${trigger.match ?? 'word'}.short`) }) : t('automations.trigger.keyword.empty')
      }
      case 'button_reply': return trigger.reply_ids?.length ? t('automations.trigger.button_reply.detail', { ids: excerpt(trigger.reply_ids.join(t('automations.listJoin')), 70) }) : t('automations.trigger.button_reply.any')
      case 'message_received': return t(trigger.new_conversation_only ? 'automations.trigger.message_received.newOnly' : 'automations.trigger.message_received.hint')
      case 'campaign_reply': return t('automations.trigger.campaign_reply.detail', { time: wait((trigger.within_hours ?? 72) * 60) })
      case 'cart_abandoned': return t('automations.trigger.cart_abandoned.detail', { time: wait(trigger.after_minutes ?? 60) })
      case 'contact_tagged': return t('automations.trigger.contact_tagged.detail', { tag: refs.tagName(trigger.tag_id) ?? t('automations.unknown.tag') })
      case 'customer_inactive': return trigger.days ? t('automations.trigger.customer_inactive.detail', { time: wait(trigger.days * 1440) }) : t('automations.trigger.customer_inactive.hint')
      default: return t(`automations.trigger.${trigger.type}.hint`)
    }
  }

  function value(c: Condition): string {
    const spec = conditionSpec(c.field)
    const one = (v: unknown): string => {
      switch (spec?.kind) {
        case 'language': return v === 'ar' || v === 'en' ? t(`automations.language.${v}`) : String(v ?? '')
        case 'tag': return refs.tagName(typeof v === 'string' ? v : null) ?? t('automations.unknown.tag')
        case 'tier': return typeof v === 'string' ? t(`customers.tier.${v}`) : ''
        case 'status': return typeof v === 'string' ? t(`order.status.${v}`) : ''
        case 'payment': return v === 'cod' || v === 'prepaid' ? t(`automations.payment.${v}`) : String(v ?? '')
        case 'bool': return t(v ? 'automations.yes' : 'automations.no')
        case 'int': return typeof v === 'number' ? n(v) : ''
        case 'money': return typeof v === 'number' ? formatMoney({ amount: v, currency: 'EGP' }, locale.value) : ''
        default: return typeof v === 'string' ? `«${v}»` : String(v ?? '')
      }
    }
    return Array.isArray(c.value) ? c.value.map(one).join(t('automations.listJoin')) : one(c.value)
  }
  /** "orders ≥ 3", "has the tag «VIP»". A condition the form does not know is printed as it is stored. */
  function condition(c: Condition | undefined): string {
    if (!c?.field) return t('automations.condition.none')
    if (!conditionEditable(c)) return `${c.field} ${c.op}`
    const { base, key } = conditionField(c.field)
    const field = base === 'contact.attribute' ? t('automations.condition.field.attributeNamed', { name: refs.fieldLabel(key) ?? key }) : t(`automations.condition.field.${base.replace('.', '_')}`)
    if (c.op === 'exists' || c.op === 'not_exists') return t(`automations.condition.sentence.${c.op}`, { field })
    return t(`automations.condition.sentence.${c.op}`, { field, value: value(c) })
  }

  function who(step: Step): string {
    const person = refs.memberName(step.user_id) ?? (step.user_id ? t('automations.unknown.person') : null)
    const team = refs.teamName(step.team_id) ?? (step.team_id ? t('automations.unknown.team') : null)
    return [person, team].filter(Boolean).join(t('automations.listJoin'))
  }

  /** The card's first line. */
  function stepTitle(step: Step): string {
    switch (step.type) {
      case 'send_template': return step.template?.name ? t('automations.step.send_template.named', { name: step.template.name }) : t('automations.step.send_template.title')
      case 'wait': return t('automations.step.wait.named', { time: wait(step.minutes) })
      case 'branch': return t('automations.step.branch.named', { condition: condition(step.condition) })
      case 'tag': return t(`automations.step.tag.${step.action === 'remove' ? 'remove' : 'add'}`, { tag: refs.tagName(step.tag_id) ?? t('automations.unknown.tag') })
      case 'assign': return who(step) ? t('automations.step.assign.named', { who: who(step) }) : t('automations.step.assign.title')
      case 'handoff': return who(step) ? t('automations.step.handoff.named', { who: who(step) }) : t('automations.step.handoff.title')
      case 'set_field': return step.key ? t('automations.step.set_field.named', { field: refs.fieldLabel(step.key) ?? step.key }) : t('automations.step.set_field.title')
      default: return t(`automations.step.${step.type}.title`)
    }
  }
  /** The card's second line (may be empty). */
  function stepDetail(step: Step): string {
    switch (step.type) {
      case 'send_text': return excerpt(stepText(step, locale.value)) || t('automations.step.send_text.empty')
      case 'send_template': return step.template?.name ? t('automations.step.send_template.detail', { language: step.template.language ?? '', n: n(step.template.params?.length ?? 0) }) : t('automations.step.send_template.empty')
      case 'wait': return t('automations.step.wait.hint')
      case 'branch': return ''
      case 'tag': return step.tag_id ? '' : t('automations.step.tag.empty')
      case 'assign': return who(step) ? t('automations.step.assign.hint') : t('automations.step.assign.empty')
      case 'handoff': return step.note ? excerpt(step.note) : t('automations.step.handoff.hint')
      case 'set_field': return typeof step.value === 'string' && step.value ? excerpt(step.value, 60) : step.key ? t('automations.step.set_field.clears') : t('automations.step.set_field.empty')
      case 'create_note': return excerpt(typeof step.text === 'string' ? step.text : '') || t('automations.step.create_note.empty')
      case 'webhook': return host(step.url) || t('automations.step.webhook.empty')
      case 'stop': return t('automations.step.stop.hint')
      default: return ''
    }
  }
  function host(url: string | undefined): string {
    try { return url ? new URL(url).host : '' } catch { return '' }
  }
  /** A step by id in a list, as its title; an id that is not there reads "a step that was removed". */
  function target(steps: readonly Step[], id: string | null | undefined): string {
    if (id === null || id === undefined) return t('automations.flow.end')
    const step = steps.find((s) => s.id === id)
    return step ? stepTitle(step) : t('automations.flow.missing')
  }
  return { wait, triggerTitle, triggerDetail, condition, stepTitle, stepDetail, target }
}
