<script setup lang="ts">
/**
 * A request from Trik support to see a workspace, answered in the conversation it came in (A10, #428). The message
 * carries HQ's request link; what is asked (how long, what they may do) comes from the API, never from the text. The
 * API lets only someone who manages the team of that workspace read or answer it. The same request also opens in
 * Settings, where access can be revoked.
 */
const props = defineProps<{ workspace: string; token: string }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const name = computed(() => session.workspaces.find((w) => w.id === props.workspace)?.name ?? '')
const headers = { 'X-Workspace-Id': props.workspace }

const { data: asked, error } = useAsyncData(
  `support:access:${props.token}`,
  async () => (await call(useApi().GET('/workspace/support-access/requests/{token}', { params: { header: headers, path: { token: props.token } } }))).data,
  { immediate: !!name.value },
)
const answer = ref<'granted' | 'later' | 'answered' | null>(null)
const failure = ref('')
const busy = ref<'view' | 'act' | null>(null)
const key = { view: crypto.randomUUID(), act: crypto.randomUUID() }
const problem = computed(() => (error.value ? apiProblem(error.value) : null))
const state = computed(() => {
  if (answer.value) return answer.value
  if (!name.value || problem.value?.status === 403) return 'ownerOnly'
  if (problem.value) return problem.value.code === 'support-request-expired' || problem.value.status === 404 ? 'expired' : 'failed'
  return asked.value ? 'asked' : 'loading'
})

async function allow(mode: 'view' | 'act') {
  if (!asked.value || busy.value) return
  failure.value = ''
  busy.value = mode
  try {
    await call(useApi().POST('/workspace/support-access', {
      params: { header: { ...headers, 'Idempotency-Key': key[mode] } },
      body: { mode, duration: asked.value.duration, request: props.token },
    }))
    answer.value = 'granted'
    emit('changed')
  } catch (e) {
    if (e instanceof ApiError && e.code === 'support-request-expired') {
      // also when an earlier press went through and its answer was lost: the facts beside the chat say what is allowed
      answer.value = 'answered'
      emit('changed')
    }
    else failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <section v-if="state !== 'loading'" class="mt-2 overflow-hidden rounded-card border border-indigo/40 bg-surface" :aria-label="t('support.access.ask')">
    <div class="flex items-start gap-3 px-3.5 py-3">
      <span class="grid size-8 shrink-0 place-items-center rounded-control bg-indigo-soft text-indigo-strong"><UiIcon name="lock" :size="16" /></span>
      <div class="min-w-0 flex-1">
        <h3 class="font-semibold">{{ t('support.access.ask') }}</h3>
        <template v-if="state === 'asked' && asked">
          <p class="mt-0.5 text-caption text-muted">{{ t('support.access.askBody', { name: asked.requested_by, workspace: name }) }}</p>
          <p v-if="asked.message" class="mt-1 text-caption break-words" dir="auto">“{{ asked.message }}”</p>
          <dl class="mt-2.5 flex flex-wrap gap-x-6 gap-y-2 text-caption">
            <div><dt class="text-muted">{{ t('supportAccess.duration') }}</dt><dd class="font-semibold">{{ t(`supportAccess.durations.${asked.duration}`) }}</dd></div>
            <div><dt class="text-muted">{{ t('supportAccess.mode') }}</dt><dd class="font-semibold">{{ t(`supportAccess.modes.${asked.mode}`) }}</dd></div>
            <div><dt class="text-muted">{{ t('support.access.linkUntil') }}</dt><dd class="font-semibold"><bdi>{{ formatDateTime(asked.expires_at, locale) }}</bdi></dd></div>
          </dl>
        </template>
        <p v-else class="mt-0.5 text-caption text-muted" role="status">{{ t({ granted: 'support.access.granted', later: 'support.access.dismissed', expired: 'supportAccess.expired', answered: 'support.access.answered', ownerOnly: 'support.access.ownerOnly', failed: 'errors.generic', loading: 'errors.generic', asked: 'errors.generic' }[state]) }}</p>
      </div>
    </div>
    <div v-if="state === 'asked' && asked" class="border-t border-line bg-surface-page px-3.5 py-2.5">
      <UiAlert v-if="failure" tone="danger" live="assertive" class="mb-2">{{ failure }}</UiAlert>
      <div class="flex flex-wrap items-center gap-2">
        <p class="min-w-48 flex-1 text-caption text-muted">{{ t('supportAccess.never') }}</p>
        <div class="flex flex-wrap gap-2 max-md:w-full max-md:[&>*]:flex-1">
          <UiButton size="sm" variant="secondary" :disabled="!!busy" @click="answer = 'later'">{{ t('supportAccess.notNow') }}</UiButton>
          <UiButton v-if="asked.mode === 'act'" size="sm" variant="secondary" :loading="busy === 'view'" :disabled="!!busy" @click="allow('view')">{{ t('support.access.viewOnly') }}</UiButton>
          <UiButton size="sm" class="max-md:order-first max-md:!flex-[1_0_100%]" :loading="busy === asked.mode" :disabled="!!busy" @click="allow(asked.mode)">{{ t('support.access.allow') }}</UiButton>
        </div>
      </div>
    </div>
  </section>
</template>
