<script setup lang="ts">
import type { ApiProblem } from '~/utils/problem'

// Shown instead of the page when /auth/me failed with something other than 401 (rate limited, no network, the API
// down): we don't know who is signed in, so the sign-in page would be wrong.
const props = defineProps<{ problem: ApiProblem }>()
const { t } = useI18n()
const session = useSessionStore()
const retrying = ref(false)

const route = useRoute()

async function retry() {
  retrying.value = true
  try {
    await session.load()
    // Back: the auth middleware's checks, now that we know who is signed in (the page itself just renders).
    const mode = route.meta.auth ?? 'required'
    if (mode === 'required' && !session.user) await navigateTo({ path: '/sign-in', query: { next: route.fullPath } }, { replace: true })
    if (mode === 'guest' && session.user) await navigateTo('/', { replace: true })
  } catch {
    // still failing: the panel stays, with the new reason
  } finally {
    retrying.value = false
  }
}
</script>

<template>
  <main class="grid min-h-dvh place-items-center bg-surface-page px-6">
    <UiProblemState kind="unavailable" centered :title="t('sessionUnavailable.title')" :body="t(problemMessageKey(props.problem))">
      <UiButton :loading="retrying" @click="retry">{{ t('sessionUnavailable.retry') }}</UiButton>
    </UiProblemState>
  </main>
</template>
