import { render } from 'preact'
import { useCallback, useEffect, useState } from 'preact/hooks'

type Both = { ar: string; en: string }
interface Box {
  found: boolean
  confirmation: { state: string; tone: string; label: Both; detail: Both | null }
  risk: { band: string; score: number; label: Both; detail: Both } | null
  address: { state: string; score: number | null; label: Both }
  chat_url: string
  can_send_again: boolean
}
type State = { is: 'loading' | 'failed' | 'off' | 'unknown' } | { is: 'ready'; box: Box }

export default async () => {
  render(<OrderBox />, document.body)
}

const t = (key: string) => shopify.i18n.translate(key)
/** Trik's own words come in both languages; the locale file says which one the admin reads. */
const say = (both: Both | null | undefined) => (both ? both[t('language') === 'ar' ? 'ar' : 'en'] : '')

// Shopify's badges have these colours and no others: Trik's lime for "confirmed" is their green
const TONES: Record<string, 'success' | 'info' | 'warning' | 'critical' | 'neutral'> = { confirmed: 'success', info: 'info', warning: 'warning', danger: 'critical' }
const RISK: Record<string, 'success' | 'warning' | 'critical'> = { low: 'success', medium: 'warning', high: 'critical' }

/** The order's phone for the "Call" link, from Shopify itself: Trik doesn't send phone numbers to a page. */
async function phoneOf(id: string): Promise<string | null> {
  try {
    const { data } = await shopify.query<{ order: { phone: string | null; shippingAddress: { phone: string | null } | null; billingAddress: { phone: string | null } | null } | null }>(
      'query Phone($id: ID!) { order(id: $id) { phone shippingAddress { phone } billingAddress { phone } } }', { variables: { id } })
    const phone = data?.order?.shippingAddress?.phone ?? data?.order?.billingAddress?.phone ?? data?.order?.phone
    return phone ? phone.replace(/[^\d+]/g, '') : null
  } catch {
    return null
  }
}

function OrderBox() {
  const gid = shopify.data.selected[0]?.id ?? ''
  const id = /(\d+)$/.exec(gid)?.[1] ?? ''
  const [state, setState] = useState<State>({ is: 'loading' })
  const [phone, setPhone] = useState<string | null>(null)
  const [note, setNote] = useState('')
  const [sending, setSending] = useState(false)

  // a path is the app's own address (shopify.app.embedded.toml), and Shopify adds the ID token to it
  const load = useCallback(async () => {
    try {
      const response = await fetch('/v1/store-pages/orders/lookup', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ external_ids: [id] }) })
      if (response.status === 401 || response.status === 404) return setState({ is: 'off' })
      if (!response.ok) return setState({ is: 'failed' })
      const box = ((await response.json()) as { data: Box[] }).data[0]
      setState(box?.found ? { is: 'ready', box } : { is: 'unknown' })
    } catch {
      setState({ is: 'failed' })
    }
  }, [id])
  useEffect(() => {
    void load()
    void phoneOf(gid).then(setPhone)
  }, [load, gid])

  async function sendAgain() {
    setSending(true)
    setNote('')
    try {
      const response = await fetch(`/v1/store-pages/orders/${id}/send-again`, { method: 'POST', headers: { Accept: 'application/json', 'Idempotency-Key': crypto.randomUUID() } })
      const { data } = response.ok ? ((await response.json()) as { data: { result: string } }) : { data: null }
      setNote(t(data ? (data.result === 'skipped' ? 'skipped' : 'sent') : response.status === 429 ? 'tooMany' : 'notSent'))
      if (data) await load()
    } catch {
      setNote(t('notSent'))
    } finally {
      setSending(false)
    }
  }

  if (state.is === 'loading') return <s-admin-block heading="Trik"><s-spinner accessibilityLabel={t('loading')} /></s-admin-block>
  if (state.is !== 'ready') {
    return (
      <s-admin-block heading="Trik">
        <s-stack gap="base">
          <s-paragraph>{t(state.is)}</s-paragraph>
          {state.is === 'failed' && <s-button onClick={() => { setState({ is: 'loading' }); void load() }}>{t('retry')}</s-button>}
        </s-stack>
      </s-admin-block>
    )
  }

  const { confirmation, risk, address, chat_url, can_send_again } = state.box
  const scored = (label: Both, score: number | null) => (score === null ? say(label) : `${say(label)} · ${score}`)
  return (
    <s-admin-block heading="Trik">
      <s-stack gap="base">
        <Line label={t('confirmation')} note={say(confirmation.detail)}><s-badge tone={TONES[confirmation.tone] ?? 'neutral'}>{say(confirmation.label)}</s-badge></Line>
        {risk && <s-divider />}
        {risk && <Line label={t('risk')} note={say(risk.detail)}><s-badge tone={RISK[risk.band] ?? 'neutral'}>{scored(risk.label, risk.score)}</s-badge></Line>}
        <s-divider />
        <Line label={t('address')}><s-badge tone={address.state === 'clear' ? 'success' : 'warning'}>{scored(address.label, address.score)}</s-badge></Line>
        <s-stack direction="inline" gap="small-200">
          <s-button variant="primary" href={chat_url} target="_blank">{t('chat')}</s-button>
          {phone && <s-button href={`tel:${phone}`}>{t('call')}</s-button>}
          <s-button disabled={!can_send_again} loading={sending} onClick={sendAgain}>{t('again')}</s-button>
        </s-stack>
        {note && <s-text color="subdued">{note}</s-text>}
      </s-stack>
    </s-admin-block>
  )
}

function Line({ label, note, children }: { label: string; note?: string; children: preact.ComponentChildren }) {
  return (
    <s-grid gridTemplateColumns="1fr auto" gap="base" alignItems="center">
      <s-stack gap="none">
        <s-text>{label}</s-text>
        {note && <s-text color="subdued">{note}</s-text>}
      </s-stack>
      {children}
    </s-grid>
  )
}
