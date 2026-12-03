<script setup lang="ts">
import type { components } from '~/types/api'

/** One request to Trik support: the conversation, and a reply. */
type Detail = components['schemas']['SupportTicketDetail']

const { t, locale } = useI18n()
const route = useRoute()
const toast = useToast()
const ticket = ref<Detail | null>(null)
const reply = ref('')
const busy = ref(false)
const id = computed(() => String(route.params.id))
useHead({ title: () => `${ticket.value ? `#${ticket.value.number}` : t('support.title')} · ${t('brand.name')}` })

async function load() {
  ticket.value = (await call(useApi().GET('/support/tickets/{ticket}', { params: { path: { ticket: id.value } } }))).data
}
onMounted(() => load().catch(() => toast.error(t('errors.generic'))))
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && load().catch(() => {}), 30_000)))
onBeforeUnmount(() => clearInterval(timer))

async function send() {
  if (!reply.value.trim()) return
  busy.value = true
  try {
    ticket.value = (await call(useApi().POST('/support/tickets/{ticket}/messages', {
      params: { path: { ticket: id.value }, header: { 'Idempotency-Key': crypto.randomUUID() } }, body: { body: reply.value.trim() },
    }))).data
    reply.value = ''
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.code === 'ticket-closed' ? 'support.closed' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    busy.value = false
  }
}
const when = (iso: string) => new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso))
</script>

<template>
  <div class="mx-auto w-full max-w-3xl px-6 py-8">
    <NuxtLink to="/support" class="text-sm text-indigo-strong hover:underline">← {{ t('support.title') }}</NuxtLink>
    <template v-if="ticket">
      <div class="mt-3 flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-bold">#{{ ticket.number }} · {{ ticket.subject }}</h1>
        <UiBadge>{{ t(`support.status.${ticket.status}`) }}</UiBadge>
      </div>
      <ol class="mt-6 flex flex-col gap-3">
        <li v-for="e in ticket.events" :key="e.id" class="max-w-[85%] rounded-2xl px-4 py-3" :class="e.author_type === 'seller' ? 'self-end bg-indigo-soft' : 'self-start border border-line bg-white'">
          <p class="text-xs font-semibold text-muted">{{ e.author_type === 'seller' ? t('support.you') : t('support.fromTrik', { name: e.author ?? '' }) }} · {{ when(e.at) }}</p>
          <p class="mt-1 whitespace-pre-line text-[15px]" dir="auto">{{ e.body }}</p>
        </li>
      </ol>
      <form v-if="ticket.status !== 'closed'" class="mt-6 flex flex-col gap-2" @submit.prevent="send">
        <label class="sr-only" for="reply">{{ t('support.reply') }}</label>
        <textarea id="reply" v-model="reply" rows="3" maxlength="5000" dir="auto" :placeholder="t('support.reply')" class="rounded-xl border border-line px-3 py-2 text-[15px] focus:outline-none focus:ring-2 focus:ring-indigo" />
        <div class="flex justify-end"><UiButton type="submit" :loading="busy" :disabled="!reply.trim()">{{ t('support.send') }}</UiButton></div>
      </form>
      <p v-else class="mt-6 text-sm text-muted">{{ t('support.closed') }}</p>
    </template>
  </div>
</template>
