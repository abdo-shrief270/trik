<script setup lang="ts">
import type { components } from '~/types/api'

/** Contact Trik support (help desk D1): your requests, and a new one. The app adds where you were and the last problem. */
type Ticket = components['schemas']['SupportTicket']

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const config = useRuntimeConfig()
useHead({ title: () => `${t('support.title')} · ${t('brand.name')}` })

const tickets = ref<Ticket[]>([])
const subject = ref('')
const body = ref('')
const busy = ref(false)
const from = typeof route.query.from === 'string' ? route.query.from.slice(0, 200) : null

onMounted(async () => {
  try {
    tickets.value = (await call(useApi().GET('/support/tickets'))).data
  } catch {
    toast.error(t('errors.generic'))
  }
})

async function send() {
  if (subject.value.trim().length < 3 || body.value.trim().length < 3) return
  busy.value = true
  try {
    const session = useSessionStore()
    const created = (await call(useApi().POST('/support/tickets', {
      params: { header: { 'Idempotency-Key': crypto.randomUUID(), ...(session.workspaceId ? { 'X-Workspace-Id': session.workspaceId } : {}) } },
      body: {
        subject: subject.value.trim(), body: body.value.trim(),
        context: { route: from, app_version: (config.public.appVersion as string) || null, problem_code: lastProblem.code, request_id: lastProblem.request_id },
      },
    }))).data
    toast.success(t('support.sent'))
    await router.push(`/support/${created.id}`)
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    busy.value = false
  }
}
const when = (iso: string) => new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso))
const tone = (s: string) => (s === 'waiting' ? 'warning' : s === 'solved' || s === 'closed' ? 'success' : 'neutral')
</script>

<template>
  <div class="mx-auto w-full max-w-3xl px-6 py-8">
    <h1 class="text-2xl font-bold">{{ t('support.title') }}</h1>
    <p class="mt-1 text-[15px] text-muted">{{ t('support.sub') }}</p>

    <form class="mt-6 flex flex-col gap-3 rounded-2xl border border-line bg-white p-6" @submit.prevent="send">
      <UiInput v-model="subject" :label="t('support.subject')" maxlength="200" />
      <label class="flex flex-col gap-1 text-sm font-semibold" for="support-body">{{ t('support.body') }}</label>
      <textarea id="support-body" v-model="body" rows="5" maxlength="5000" dir="auto" class="rounded-xl border border-line px-3 py-2 text-[15px] focus:outline-none focus:ring-2 focus:ring-indigo" />
      <p class="text-xs text-muted">{{ t('support.contextNote') }}</p>
      <div class="flex justify-end"><UiButton type="submit" :loading="busy" :disabled="subject.trim().length < 3 || body.trim().length < 3">{{ t('support.send') }}</UiButton></div>
    </form>

    <h2 class="mt-8 text-lg font-bold">{{ t('support.mine') }}</h2>
    <ul class="mt-3 divide-y divide-line rounded-2xl border border-line bg-white">
      <li v-for="tk in tickets" :key="tk.id">
        <NuxtLink :to="`/support/${tk.id}`" class="flex items-center gap-3 px-5 py-3 hover:bg-paper">
          <span class="font-medium">#{{ tk.number }} · {{ tk.subject }}</span>
          <UiBadge class="ms-auto" :tone="tone(tk.status)">{{ t(`support.status.${tk.status}`) }}</UiBadge>
          <span class="text-sm text-muted">{{ when(tk.updated_at) }}</span>
        </NuxtLink>
      </li>
      <li v-if="!tickets.length" class="px-5 py-6 text-center text-muted">{{ t('support.none') }}</li>
    </ul>
  </div>
</template>
