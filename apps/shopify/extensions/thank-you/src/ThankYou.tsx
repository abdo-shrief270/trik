import '@shopify/ui-extensions/preact'
import { render } from 'preact'
import { useEffect, useState } from 'preact/hooks'

/**
 * The embedded pages' host (application_url in shopify.app.embedded.toml): a checkout extension has no address of its own to
 * start from. Change both together.
 */
export const API = 'https://embed.trik.chat'

export default async () => {
  render(<ThankYou />, document.body)
}

/** Cash on delivery as Shopify names it, or a payment method the shop made by hand; what is paid online has nothing to confirm. */
const TO_CONFIRM = ['paymentOnDelivery', 'manualPayment']

/** The link, or null whenever something is missing: the shopper's page never shows an error of Trik's. */
async function confirmLink(order: string, number: string | undefined): Promise<string | null> {
  try {
    const token = await shopify.sessionToken.get()
    const query = new URLSearchParams({ order, language: shopify.i18n.translate('language') === 'ar' ? 'ar' : 'en', ...(number ? { number } : {}) })
    const response = await fetch(`${API}/v1/store-pages/shopper/confirm-link?${query}`, { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } })
    const url = response.ok ? ((await response.json()) as { data?: { url?: unknown } }).data?.url : null
    return typeof url === 'string' && url.startsWith('https://wa.me/') ? url : null
  } catch {
    return null
  }
}

function ThankYou() {
  const t = (key: string) => shopify.i18n.translate(key)
  const editing = shopify.extension.editor !== undefined // the seller looks at it in the checkout editor
  const confirmation = shopify.orderConfirmation.value
  const order = /(\d+)$/.exec(confirmation?.order.id ?? '')?.[1]
  const cash = shopify.selectedPaymentOptions.value.some((option) => TO_CONFIRM.includes(option.type))
  const [url, setUrl] = useState<string | null>(null)

  useEffect(() => {
    if (order && cash && !editing) void confirmLink(order, confirmation?.number).then(setUrl)
  }, [order, cash, editing, confirmation?.number])

  if (!editing && !url) return null
  return (
    <s-section heading={t('title')}>
      <s-stack gap="base" alignItems="center">
        <s-paragraph>{t('text')}</s-paragraph>
        <s-button variant="primary" {...(url ? { href: url, target: '_blank' as const } : {})}>{t('button')}</s-button>
        <s-text color="subdued" type="small">{t('change')}</s-text>
      </s-stack>
    </s-section>
  )
}
