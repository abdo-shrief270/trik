/**
 * What a list searches for ('': nothing), kept while the app is open so that coming back from a page finds the same
 * list. In memory only: a search is a customer's name or number, and an address stays in the browser's history, in
 * shared links and in server logs (as in the inbox, `useInboxSearch()`). It belongs to one person in one workspace:
 * whoever signs in next in this tab starts empty.
 */
function useKeptSearch(list: string) {
  const session = useSessionStore()
  const mine = () => `${session.user?.id}:${session.workspaceId}`
  const kept = useState(`search:${list}`, () => ({ of: '', text: '' }))
  return computed({ get: () => (kept.value.of === mine() ? kept.value.text : ''), set: (text: string) => (kept.value = { of: mine(), text }) })
}
/** The customers list: a name or a number. */
export const useCustomerSearch = () => useKeptSearch('customers')
/** The orders list: a customer's number (set it, then open `/orders`, to show one customer's orders). */
export const useOrderSearch = () => useKeptSearch('orders')
