import { statusTone } from '../../layers/orders/utils/orders'
import { searchItems, searchText } from '~/utils/search'

/**
 * Joins the command bar to GET /search while the `command_bar` feature is on: customers, orders and conversations, each only for
 * people who may see them (the API leaves the others out). Called once, by AppCommandBar. Nothing typed is kept.
 */
export function useServerSearch() {
  const { t, locale } = useI18n()
  const { optIn } = useFeatures()
  const command = useCommandBar()
  const when = useWhen()

  async function search(query: Parameters<typeof searchText>[0], signal: AbortSignal) {
    const q = searchText(query)
    if (!q) return []
    try {
      const { data } = await call(useApi().GET('/search', { params: { ...inWorkspace(), query: { q, limit: 5 } }, signal }))
      return searchItems(data, query, {
        groups: { customers: t('nav.contacts'), orders: t('nav.orders'), conversations: t('shell.command.conversations') },
        noName: t('contacts.noName'), closed: t('inbox.closed'),
        number: orderNo, phone: formatPhone, money: (m) => formatMoney(m, locale.value), when: (iso) => when(iso),
        unread: (n) => t('shell.unreadCount', { n: formatNumber(n, locale.value) }),
        status: (s) => ({ tone: statusTone(s), label: s === 'confirmed' ? t('ui.trikd') : t(`order.status.${s}`) }),
      })
    } catch (e) {
      // turned off a moment ago: pages and actions still work, and nothing looks broken
      if (e instanceof ApiError && e.status === 404) return []
      throw e
    }
  }
  watch(() => optIn('command_bar'), (on) => command.provideSearch(on ? search : null), { immediate: true })
  onScopeDispose(() => command.provideSearch(null))
}
