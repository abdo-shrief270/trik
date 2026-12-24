<script setup lang="ts">
import type { ApiProblem } from '~/utils/problem'

// Shown instead of the page when /auth/me failed with something other than 401 (rate limited, no network, the API
// down): we don't know who is signed in, so the sign-in page would be wrong.
const props = defineProps<{ problem: ApiProblem }>()
const online = useOnline()
const kind = computed(() => cantLoadKind(props.problem, online.value))
const session = useSessionStore()
const retrying = ref(false)

const route = useRoute()

async function retry() {
  if (retrying.value) return
  retrying.value = true
  try {
    await session.load()
    // Back: the auth middleware's checks, now that we know who is signed in (the page itself just renders).
    const mode = route.meta.auth ?? 'required'
    if (mode === 'required' && !session.user) await navigateTo({ path: '/sign-in', query: { next: route.fullPath } }, { replace: true })
    if (mode === 'guest' && session.user) await navigateTo(safeNext(route.query.next), { replace: true })
  } catch {
    // still failing: the panel stays, with the new reason
  } finally {
    retrying.value = false
  }
}
</script>

<template>
  <NuxtLayout name="plain">
    <CantLoad :kind="kind" :reference="problem.requestId" :wait="problem.retryAfter" :retrying="retrying" @retry="retry" />
  </NuxtLayout>
</template>
