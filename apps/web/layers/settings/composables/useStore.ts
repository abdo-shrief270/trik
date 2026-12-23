import type { components } from '~/types/api'

/** One connected store by the route's id (the API lists them; a workspace has a handful). `store` is null when it is gone. */
export function useStore() {
  const route = useRoute()
  const session = useSessionStore()
  const id = computed(() => String(route.params.store ?? ''))
  const { data, status, error, refresh } = useAsyncData(
    () => `store:${session.workspaceId}:${id.value}`,
    async (): Promise<components['schemas']['Store'] | null> => ((await call(useApi().GET('/commerce/stores', { params: inWorkspace() }))).data ?? []).find((s) => s.id === id.value) ?? null,
  )
  return { store: data, status, error, refresh }
}
