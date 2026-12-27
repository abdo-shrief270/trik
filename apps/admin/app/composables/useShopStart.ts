import type { ChecklistItem } from '../../../web/layers/ui/components/UiChecklist.vue'

/** "Start a shop" of one workspace, and its steps in words: the Start tab and the Summary's setup card say the same thing. */
export function useShopStart(workspace: () => string) {
  const { t, locale } = useI18n()
  const { day, ago, num } = useWhen()
  const api = useAdminApi()
  const start = ref<StartShop | null>(null)
  const failed = ref(false)
  async function load() {
    failed.value = false
    try {
      start.value = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/start', { params: { path: { workspace: workspace() } } }))).data
    } catch {
      failed.value = true
    }
  }

  useLive(['workspaces', 'channels', 'features'], async () => {
    if (!start.value || askingWhatsApp.value) return
    const fresh = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/start', { params: { path: { workspace: workspace() } } }), false, true)).data
    // what WhatsApp said about the message when somebody asked is not asked again here
    const asked = start.value.steps.find((s) => s.id === 'template')
    start.value = { ...fresh, steps: fresh.steps.map((s) => (s.id === 'template' && s.note === 'not_asked' && asked ? asked : s)) }
  }, { gap: 10_000 })

  /** Whether WhatsApp approved the message, when Trik doesn't know: asked with the shop's credentials, so only when somebody presses. */
  const askingWhatsApp = ref(false)
  async function askWhatsApp() {
    if (askingWhatsApp.value) return
    askingWhatsApp.value = true
    try {
      const { steps } = (await adminCall(() => api.GET('/admin/workspaces/{workspace}/start', { params: { path: { workspace: workspace() }, query: { check: 'whatsapp' } } }))).data
      if (start.value) start.value.steps = steps
    } finally {
      askingWhatsApp.value = false
    }
  }

  const recent = (iso: string) => cairoDay(iso) >= addDays(cairoDay(new Date()), -1)
  /** "today 10:12" while it is news, then the day: inside a sentence, so in small letters and without the comma. */
  const date = (iso: string) => (recent(iso) ? whenText(iso, locale.value, { today: t('start.today'), yesterday: t('start.yesterday') }).replace(/[،,] /, ' ') : day(iso, 'short'))
  const phone = (v: string) => `⁦${v}⁩`
  const platform = (p: string) => t(`start.platforms.${p}`)

  /** Trik counts orders up to 1,000 here: "1,000+" beyond. */
  const many = (s: StartStep) => (s.more ? `⁦${num(s.count)}+⁩` : num(s.count))
  /** The line beside a step's title. */
  function meta(s: StartStep): string | undefined {
    const at = s.at ? date(s.at) : null
    if (s.state === 'off' || s.waits_for) return t(s.id === 'whatsapp' && s.waits_for === 'features' ? 'start.steps.whatsapp.none' : `start.waits.${s.waits_for ?? 'features'}`)
    if (s.state === 'unknown') return t(s.note === 'not_asked' ? 'start.steps.template.notAsked' : 'start.steps.template.unknown')
    switch (s.id) {
      case 'whatsapp': return s.state !== 'done' ? t('start.steps.whatsapp.none') : s.note === 'test_number' ? t('start.steps.whatsapp.test') : s.phone ? phone(s.phone) : at ?? undefined
      case 'template':
        if (s.state === 'pending') return t('start.steps.template.pending')
        if (s.state === 'done') return at ? t('start.steps.template.approved', { when: at }) : undefined
        return s.note === 'rejected' ? t('start.steps.template.rejected') : t('start.steps.template.none')
      case 'store': {
        if (s.state !== 'done') return t('start.steps.store.none')
        if (s.note === 'without_store') return t('start.steps.store.without')
        const orders = !s.count ? t('start.steps.store.noOrders') : s.last_at && s.count > 20 ? t('start.steps.store.last', { ago: ago(s.last_at) }) : t('start.steps.store.orders', { n: many(s) }, s.count)
        return [s.platforms.map(platform).join(t('states.listSep')), orders].join(' · ')
      }
      case 'confirmation': return s.state === 'done' ? (at ? t('start.steps.confirmation.since', { when: at }) : undefined) : t('start.steps.confirmation.none')
      case 'first_order': return s.state === 'done' ? [t('start.steps.first_order.count', { n: many(s) }, s.count ?? 0), at && t('start.steps.first_order.first', { when: at })].filter(Boolean).join(' · ') : t('start.steps.first_order.none')
      case 'team': return s.state === 'pending' ? t('start.steps.team.open', { n: num(s.count) }, s.count ?? 0) : s.state === 'done' ? t('start.steps.team.members', { n: num(s.count) }, s.count ?? 0) : t('start.steps.team.alone')
      case 'two_factor': return s.state === 'done' ? at ?? undefined : t('start.steps.two_factor.optional')
      default: return s.state === 'done' ? at ?? undefined : t('start.steps.email.none')
    }
  }
  /** What to do about it, or what they are waiting for. */
  function body(s: StartStep): string | undefined {
    if (s.id === 'whatsapp' && s.state === 'todo') return t(s.waits_for ? 'start.steps.whatsapp.first' : 'start.steps.whatsapp.send')
    if (s.id === 'template' && s.state === 'pending') return [s.at && t('start.sent', { when: date(s.at) }), t('start.steps.template.wait')].filter(Boolean).join(' ')
    if (s.note === 'not_asked') return t('start.steps.template.ask')
    if (s.id === 'template' && s.note === 'rejected') return t('start.steps.template.fix')
    if (s.id === 'team' && s.state === 'pending') return s.at ? t('start.steps.team.wait', { when: date(s.at) }) : undefined
    return undefined
  }

  /** The checklist, as the shop sees it on its home page. `started`: the features are on, so there is something to send. */
  function items(steps: readonly StartStep[], started: boolean, guided?: (s: StartStep) => boolean): ChecklistItem[] {
    return steps.map((s) => {
      const state = stepLook(s, started)
      const action = !guided ? undefined : s.state === 'unknown' ? t(askingWhatsApp.value ? 'start.askingWhatsApp' : 'start.askWhatsApp') : state === 'todo' && guided(s) ? t('start.copyGuide') : undefined
      return { id: s.id, state, title: t(`start.steps.${s.id}.title`), meta: meta(s), body: body(s), actionLabel: action }
    })
  }

  return { start, failed, load, items, askWhatsApp }
}
