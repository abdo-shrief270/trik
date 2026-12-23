/**
 * What the customers list searches for ('': nothing), kept while the app is open so that coming back from a profile
 * finds the same list. In memory only: a search is a customer's name or number, and an address stays in the browser's
 * history, in shared links and in server logs (as in the inbox, `useInboxSearch()`). It belongs to one person in one
 * workspace: whoever signs in next in this tab starts empty.
 */
export function useCustomerSearch() {
  const session = useSessionStore()
  const mine = () => `${session.user?.id}:${session.workspaceId}`
  const kept = useState('customers-search', () => ({ of: '', text: '' }))
  if (kept.value.of !== mine()) kept.value = { of: mine(), text: '' }
  return computed({ get: () => kept.value.text, set: (text: string) => (kept.value = { of: mine(), text }) })
}
