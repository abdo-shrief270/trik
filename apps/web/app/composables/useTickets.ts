/** The person's requests to Trik support (newest first, 50 at most), shared by the list and the open request. */
export function useTickets() {
  const session = useSessionStore()
  const { data, error, status, refresh } = useAsyncData(
    () => `support:tickets:${session.user?.id}`,
    async () => (await call(useApi().GET('/support/tickets'))).data,
    { default: (): Ticket[] | null => null, dedupe: 'defer' },
  )
  return {
    tickets: data,
    counts: computed(() => (data.value ? ticketCounts(data.value) : null)),
    problem: computed(() => (error.value ? apiProblem(error.value) : null)),
    loading: computed(() => status.value === 'pending' || status.value === 'idle'),
    refresh,
  }
}
