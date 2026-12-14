import { accessNotice, billingErrorKey, rememberCheckout, safeCheckoutUrl, type Checkout, type Subscription } from '../utils/billing'

/**
 * The workspace's subscription, read once per workspace and shared by the banner above every page and the billing
 * screens (`refresh()` after any change). Null where billing is not on, or for a member who may not see it: the API
 * gives the access state only with `billing.subscription.view`.
 *
 *   const { sub, notice, canManage, refresh } = useBilling()
 */
export function useBilling() {
  const session = useSessionStore()
  const { can } = usePermissions()
  const { enabled } = useFeatures()
  const mayView = computed(() => enabled('billing') && can('billing.subscription.view'))
  const canManage = computed(() => can('billing.subscription.manage'))

  const { data: sub, status, error, refresh } = useAsyncData(
    () => `billing-subscription:${session.workspaceId}`,
    async (): Promise<Subscription | null> => {
      if (!session.workspaceId || !mayView.value) return null
      return (await call(useApi().GET('/billing/subscription', { params: inWorkspace() }))).data
    },
    { watch: [() => session.workspaceId, mayView], default: () => null },
  )

  const notice = computed(() => accessNotice(sub.value, canManage.value))
  const problem = computed(() => (error.value instanceof ApiError ? error.value : error.value ? new ApiError(toProblem(0, null)) : null))
  return { sub, status, problem, refresh, notice, mayView, canManage }
}

/** The message for a failed billing call, in the user's language (never the server's English text or a raw code). */
export function useBillingError() {
  const { t } = useI18n()
  return (e: unknown): string => t(e instanceof ApiError ? billingErrorKey(e.problem) : 'errors.generic')
}

/**
 * A file the API serves only with the session and its headers (a printable invoice, an export), so a plain link
 * cannot open it. Throws ApiError like `call()`.
 */
export async function billingFile(path: string, accept: string, headers: Record<string, string> = inWorkspace().header): Promise<Response> {
  const base = useRuntimeConfig().public.apiBase.replace(/\/$/, '')
  let res: Response
  try {
    res = await fetch(`${base}${path}`, { credentials: 'include', headers: { Accept: accept, ...headers } })
  } catch {
    throw new ApiError(toProblem(0, null))
  }
  if (!res.ok) throw new ApiError(toProblem(res.status, await res.json().catch(() => null)))
  return res
}

/** Hands a fetched file to the browser's downloads. */
export function saveBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const a = Object.assign(document.createElement('a'), { href: url, download: filename })
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 60_000)
}

/** Sends the browser to a checkout the API made (remembering its gateway for the fake checkout page). False: no usable URL. */
export function goToCheckout(checkout: Checkout | null | undefined): boolean {
  const url = safeCheckoutUrl(checkout?.url)
  if (!checkout || !url) return false
  rememberCheckout(sessionStorage, checkout)
  window.location.assign(url)
  return true
}

/**
 * "Pay" on an open invoice: a checkout at the gateway, one call at a time, the same Idempotency-Key when the same
 * invoice is retried after a network failure.
 */
export function usePayInvoice() {
  const explain = useBillingError()
  const toast = useToast()
  const { t } = useI18n()
  const paying = ref<string | null>(null)
  const attempt = useAttempt(async (key: string, invoiceId: string) =>
    (await call(useApi().POST('/billing/invoices/{invoice}/pay', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { invoice: invoiceId } } }))).data)

  async function pay(invoiceId: string): Promise<void> {
    if (attempt.busy.value) return
    paying.value = invoiceId
    try {
      const checkout = await attempt.run(invoiceId)
      if (checkout && !goToCheckout(checkout)) toast.error(t('billing.errors.gateway-unavailable'))
    } catch (e) {
      toast.error(explain(e))
    } finally {
      paying.value = null
    }
  }
  return { pay, paying: readonly(paying) }
}
