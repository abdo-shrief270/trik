<script setup lang="ts">
import { campaignError } from '../utils/campaigns'
import { consentFor, consentTone, type ConsentEntry, type ContactConsent, type ConsentStatus } from '../utils/consent'

/**
 * A customer's messaging consent (the inbox's customer panel): whether they may get marketing and utility
 * messages, who recorded it and when, the full history, and for owners and admins recording an opt-in (with the
 * attestation) or an opt-out. Renders nothing where Campaigns is not rolled out (404) or the member can't see it.
 */
const props = defineProps<{ contactId: string | null | undefined }>()
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()

const consent = ref<ContactConsent | null>(null)
const state = ref<'loading' | 'ready' | 'error' | 'hidden'>('loading')
const canManage = computed(() => can('contacts.consent.manage'))
// declared before `load` runs (the watcher below is immediate): a `const` read before its line is a ReferenceError
const history = ref<ConsentEntry[] | null>(null)
const showHistory = ref(false)
const historyFailed = ref(false)

async function load() {
  const contact = props.contactId
  consent.value = null
  history.value = null
  showHistory.value = false
  if (!contact || !can('contacts.consent.view')) return void (state.value = 'hidden')
  state.value = 'loading'
  const before = { ...lastProblem }
  try {
    const data = (await call(useApi().GET('/contacts/{contact}/consent', { params: { ...inWorkspace(), path: { contact } } }))).data
    if (props.contactId !== contact) return
    consent.value = data
    state.value = 'ready'
  } catch (e) {
    if (props.contactId !== contact) return
    state.value = e instanceof ApiError && (e.status === 404 || e.status === 403) ? 'hidden' : 'error'
    // "not rolled out here" is an answer, not a problem to send along with a support request
    if (state.value === 'hidden') Object.assign(lastProblem, before)
  }
}
watch(() => [props.contactId, can('contacts.consent.view')], load, { immediate: true })

const marketing = computed(() => consentFor(consent.value, 'marketing'))
const status = computed<ConsentStatus>(() => marketing.value?.status ?? 'none')

// ---- history (asked for on demand) ----------------------------------------------------------------------------------
async function toggleHistory() {
  showHistory.value = !showHistory.value
  if (showHistory.value && history.value === null) await loadHistory()
}
async function loadHistory() {
  const contact = props.contactId
  if (!contact) return
  historyFailed.value = false
  try {
    const res = await call(useApi().GET('/contacts/{contact}/consent/history', { params: { ...inWorkspace(), path: { contact }, query: { per_page: 50 } } }))
    if (props.contactId === contact) history.value = res.data ?? []
  } catch {
    historyFailed.value = true
  }
}

// ---- manage (owners and admins) -----------------------------------------------------------------------------------
const granting = ref(false)
const attested = ref(false)
const attempted = ref(false)
const saving = ref(false)
const failure = ref<string | null>(null)
function openGrant() {
  attested.value = false
  attempted.value = false
  failure.value = null
  granting.value = true
}
async function put(next: 'granted' | 'revoked') {
  const contact = props.contactId
  if (!contact || saving.value) return false
  saving.value = true
  failure.value = null
  try {
    consent.value = (await call(useApi().PUT('/contacts/{contact}/consent', {
      params: { ...inWorkspace(), path: { contact } },
      body: { purpose: 'marketing', status: next, ...(next === 'granted' ? { attested: true } : {}) },
    }))).data
    history.value = null
    if (showHistory.value) void loadHistory()
    toast.success(t(next === 'granted' ? 'consent.toast.granted' : 'consent.toast.revoked'))
    return true
  } catch (e) {
    const err = e instanceof ApiError ? campaignError(e.problem) : null
    failure.value = err ? t(err.key, err.params ?? {}) : t('errors.generic')
    if (next === 'revoked') toast.error(failure.value)
    return false
  } finally {
    saving.value = false
  }
}
async function grant() {
  attempted.value = true
  if (!attested.value) return
  if (await put('granted')) granting.value = false
}
async function revoke() {
  const ok = await confirm({ title: t('consent.revoke.title'), body: t('consent.revoke.body'), confirmLabel: t('consent.revoke.action'), tone: 'danger' })
  if (ok) await put('revoked')
}
</script>

<template>
  <section v-if="state !== 'hidden'" class="space-y-3 border-b border-line p-4 md:p-5" :aria-label="t('consent.title')">
    <h3 class="text-sm font-semibold text-muted">{{ t('consent.title') }}</h3>
    <UiSkeleton v-if="state === 'loading'" class="h-16 w-full" />
    <p v-else-if="state === 'error'" class="flex flex-wrap items-center justify-between gap-2 text-body text-muted">
      {{ t('consent.loadFailed') }}
      <UiButton variant="secondary" size="sm" @click="load">{{ t('inbox.tryAgain') }}</UiButton>
    </p>
    <template v-else-if="consent">
      <dl class="space-y-2.5 text-body">
        <div class="flex items-start justify-between gap-3">
          <dt>{{ t('consent.purpose.marketing') }}</dt>
          <dd class="text-end">
            <UiBadge :tone="consentTone(status)">{{ t(`consent.status.${status}`) }}</UiBadge>
            <span v-if="marketing?.changed_at" class="mt-1 block text-caption text-muted">
              {{ marketing.source ? t(`consent.source.${marketing.source}`) : '' }} · <bdi>{{ formatDate(marketing.changed_at, locale, 'medium') }}</bdi>
            </span>
          </dd>
        </div>
        <div class="flex items-start justify-between gap-3">
          <dt>{{ t('consent.purpose.utility') }}</dt>
          <dd><UiBadge :tone="consent.may_receive.utility ? 'success' : 'danger'">{{ t(consent.may_receive.utility ? 'consent.may.yes' : 'consent.may.no') }}</UiBadge></dd>
        </div>
      </dl>
      <p class="text-caption text-muted">{{ t(`consent.explain.${status}`) }}</p>

      <div class="flex flex-wrap items-center gap-2">
        <UiButton v-if="canManage && status !== 'granted'" variant="secondary" size="sm" @click="openGrant">{{ t('consent.grant.action') }}</UiButton>
        <UiButton v-if="canManage && status !== 'revoked'" variant="ghost" size="sm" :loading="saving && !granting" @click="revoke">{{ t('consent.revoke.action') }}</UiButton>
        <UiButton variant="ghost" size="sm" :aria-expanded="showHistory" @click="toggleHistory">{{ t(showHistory ? 'consent.history.hide' : 'consent.history.show') }}</UiButton>
      </div>

      <template v-if="showHistory">
        <p v-if="historyFailed" class="text-caption text-danger">{{ t('consent.history.failed') }}</p>
        <UiSkeleton v-else-if="history === null" class="h-12 w-full" />
        <p v-else-if="!history.length" class="text-caption text-muted">{{ t('consent.history.empty') }}</p>
        <ol v-else class="space-y-2 border-s-2 border-line ps-3" :aria-label="t('consent.history.title')">
          <li v-for="e in history" :key="e.id" class="text-caption">
            <span class="font-semibold" :class="e.status === 'granted' ? 'text-success' : 'text-danger'">{{ t(`consent.entry.${e.status}`) }}</span>
            <span class="text-muted"> · {{ t(`consent.purpose.${e.purpose}`) }} · {{ t(`consent.source.${e.source}`) }}</span>
            <span class="block text-muted"><bdi>{{ formatDateTime(e.created_at, locale) }}</bdi></span>
          </li>
        </ol>
      </template>
    </template>

    <UiModal v-model="granting" :title="t('consent.grant.title')" size="sm">
      <p class="text-body text-muted">{{ t('consent.grant.body') }}</p>
      <div class="mt-4 rounded-control border px-4 py-3" :class="attempted && !attested ? 'border-danger' : 'border-line bg-surface-sunken'">
        <UiCheckbox v-model="attested" :label="t('consent.attestOne')" :error="attempted && !attested ? t('consent.import.attestRequired') : undefined" />
      </div>
      <UiAlert v-if="failure" tone="danger" class="mt-3" live="assertive">{{ failure }}</UiAlert>
      <template #footer>
        <UiButton variant="ghost" @click="granting = false">{{ t('ui.cancel') }}</UiButton>
        <UiButton :loading="saving" @click="grant">{{ t('consent.grant.confirm') }}</UiButton>
      </template>
    </UiModal>
  </section>
</template>
