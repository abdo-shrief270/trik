<script setup lang="ts">
import type { components } from '~/types/api'
import { CURRENCIES } from '../../settings/utils/workspace'

/**
 * The connected ad accounts (W27, #222): their state, "Sync now", disconnect, and connecting one with a token from the platform. The
 * token is typed once, sent once and never shown again: the API stores it encrypted and never returns it.
 */
type Account = components['schemas']['AdAccount']
const props = defineProps<{ accounts: Account[] | null; loading?: boolean; /** Trik can read the ad platforms here (`meta.can_connect`). */ connectable?: boolean }>()
const list = computed(() => props.accounts ?? [])
const emit = defineEmits<{ changed: [] }>()
const LIMIT = 20

const { t, num, locale, currency } = useReportText()
const { can } = usePermissions()
const toast = useToast()
const confirm = useConfirm()
const manage = computed(() => can('profit.ad_spend.manage'))
const PLATFORMS = ['meta', 'tiktok', 'google', 'snapchat'] as const
const platformOptions = computed(() => PLATFORMS.map((p) => ({ value: p as string, label: t(`reports.ads.platform.${p}`) })))
const currencyOptions = computed(() => [...new Set([currency.value, ...CURRENCIES])].map((c) => ({ value: c as string, label: c as string })))
const failure = (e: unknown) => (e instanceof ApiError ? t(e.code === 'ad-account-limit' ? 'reports.ads.accountLimit' : problemMessageKey(e.problem), { n: LIMIT }) : t('errors.generic'))

const syncing = ref<string | null>(null)
async function sync(a: Account) {
  if (syncing.value) return
  syncing.value = a.id
  try {
    await call(useApi().POST('/profit/ad-accounts/{account}/sync', { params: { ...inWorkspace(), path: { account: a.id } }, body: {} }))
    toast.success(t('reports.ads.syncQueued'))
    emit('changed')
  } catch (e) {
    toast.error(failure(e))
  } finally {
    syncing.value = null
  }
}
async function disconnect(a: Account) {
  if (!(await confirm({ title: t('reports.ads.disconnectTitle', { name: a.name }), body: t('reports.ads.disconnectBody'), confirmLabel: t('reports.ads.disconnect'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/profit/ad-accounts/{account}', { params: { ...inWorkspace(), path: { account: a.id } } }))
    toast.success(t('reports.ads.disconnected'))
    emit('changed')
  } catch (e) {
    toast.error(failure(e))
  }
}

// connect, or sign in again (the same account id and platform replace its token)
const open = ref(false)
const again = ref(false)
const form = reactive({ platform: 'meta', external_id: '', name: '', currency: '', access_token: '' })
const errors = ref<Record<string, string>>({})
const problem = ref('')
function start(a?: Account) {
  again.value = !!a
  Object.assign(form, { platform: a?.platform ?? 'meta', external_id: a?.external_id ?? '', name: a?.name ?? '', currency: a?.currency ?? currency.value, access_token: '' })
  errors.value = {}
  problem.value = ''
  open.value = true
}
watch(open, (on) => { if (!on) form.access_token = '' }) // a token never waits in a closed dialog
const attempt = useAttempt((key: string, body: typeof form) => call(useApi().POST('/profit/ad-accounts', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body: { ...body, platform: body.platform as (typeof PLATFORMS)[number] } })))
const saving = attempt.busy
async function save() {
  problem.value = ''
  errors.value = {
    ...(form.external_id.trim() ? {} : { external_id: t('reports.ads.form.idMissing') }),
    ...(form.name.trim() ? {} : { name: t('reports.ads.form.nameMissing') }),
    ...(form.access_token.trim().length >= 8 ? {} : { access_token: t('reports.ads.form.tokenMissing') }),
  }
  if (Object.keys(errors.value).length) return
  try {
    const res = await attempt.run({ platform: form.platform, external_id: form.external_id.trim(), name: form.name.trim(), currency: form.currency, access_token: form.access_token.trim() })
    if (!res) return
    open.value = false
    toast.success(t('reports.ads.connected'))
    emit('changed')
  } catch (e) {
    if (e instanceof ApiError && e.problem.errors?.external_id) errors.value = { external_id: t('reports.ads.form.idWrong') }
    else if (e instanceof ApiError && e.problem.errors?.access_token) errors.value = { access_token: t('reports.ads.form.tokenMissing') }
    else problem.value = failure(e)
  }
}
const formId = useId() // more than one of these can be in the document
</script>

<template>
  <section class="rounded-card border border-line bg-surface px-3.5 py-3 max-md:px-4" :aria-label="t('reports.ads.accounts')">
    <header class="flex items-baseline justify-between gap-2"><h2 class="text-title font-semibold">{{ t('reports.ads.accounts') }}</h2><span v-if="accounts" class="text-caption text-muted">{{ t('reports.ads.accountsOf', { n: num(list.length), max: num(LIMIT) }) }}</span></header>
    <!-- "none is connected" is only true when the list was read -->
    <UiSkeletonRows v-if="!accounts && loading" shape="list" :rows="2" class="mt-2" />
    <p v-else-if="!accounts" class="mt-1.5 text-danger">{{ t('errors.generic') }} <button type="button" class="relative text-indigo hit-44" @click="emit('changed')">{{ t('inbox.retry') }}</button></p>
    <p v-else-if="!list.length" class="mt-1.5 text-muted">{{ t(connectable ? 'reports.ads.noAccounts' : 'reports.ads.unavailable') }}</p>
    <ul class="divide-y divide-line-soft">
      <li v-for="a in list" :key="a.id" class="py-3">
        <p class="flex items-start justify-between gap-2"><bdi class="min-w-0 font-semibold break-words">{{ a.name }}</bdi><UiChip class="shrink-0" :tone="a.status === 'active' ? 'ok' : a.last_error === 'token-invalid' ? 'bad' : 'warn'">{{ t(a.status === 'active' ? 'reports.ads.state.active' : a.last_error === 'token-invalid' ? 'reports.ads.state.signIn' : 'reports.ads.state.error') }}</UiChip></p>
        <p class="text-caption break-all text-muted">{{ t(`reports.ads.platform.${a.platform}`) }} · <bdi dir="ltr">{{ a.external_id }}</bdi> · {{ a.currency }}</p>
        <p v-if="a.last_error" class="mt-1 text-caption text-danger">{{ t(`reports.ads.problem.${a.last_error}`) }}<template v-if="a.last_error_at"> ({{ formatDate(a.last_error_at, locale, 'short') }})</template></p>
        <p class="mt-1 text-caption text-muted">{{ a.last_synced_at ? t('reports.ads.synced', { ago: relativeTime(a.last_synced_at, locale) }) : t('reports.ads.neverSynced') }}</p>
        <div v-if="manage" class="mt-2 flex gap-2 max-md:[&>*:first-child]:flex-1">
          <UiButton v-if="connectable && (a.last_error === 'token-invalid' || a.last_error === 'secret-unreadable')" size="sm" class="max-md:h-10" @click="start(a)">{{ t('reports.ads.reconnect') }}</UiButton>
          <UiButton v-else-if="connectable" size="sm" variant="secondary" class="max-md:h-10" :loading="syncing === a.id" @click="sync(a)"><UiIcon name="refresh" :size="14" />{{ t('reports.ads.sync') }}</UiButton>
          <UiButton size="sm" variant="ghost" class="!text-danger max-md:h-10" @click="disconnect(a)">{{ t('reports.ads.disconnect') }}</UiButton>
        </div>
      </li>
    </ul>
    <UiButton v-if="manage && connectable" block variant="secondary" :disabled="!accounts || list.length >= LIMIT" @click="start()"><UiIcon name="plus" :size="14" />{{ t('reports.ads.connect') }}</UiButton>
    <p class="mt-2 text-caption text-muted">{{ t('reports.ads.readsOnly') }}</p>

    <UiModal v-model="open" :title="t(again ? 'reports.ads.reconnectTitle' : 'reports.ads.connect')" :dismissible="!saving">
      <form :id="formId" class="space-y-3.5" novalidate @submit.prevent="save">
        <p class="text-muted">{{ t('reports.ads.form.intro') }}</p>
        <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
        <UiSelect v-model="form.platform" :label="t('reports.ads.form.platform')" :options="platformOptions" :disabled="again" />
        <UiInput v-model="form.external_id" :label="t('reports.ads.form.id')" :hint="t(`reports.ads.form.idHint.${form.platform}`)" :error="errors.external_id" dir="ltr" autocomplete="off" :disabled="again" />
        <UiInput v-model="form.name" :label="t('reports.ads.form.name')" :error="errors.name" autocomplete="off" />
        <UiSelect v-model="form.currency" :label="t('reports.ads.form.currency')" :hint="t('reports.ads.form.currencyHint')" :options="currencyOptions" />
        <UiInput v-model="form.access_token" type="password" :label="t('reports.ads.form.token')" :hint="t('reports.ads.form.tokenHint')" :error="errors.access_token" dir="ltr" autocomplete="off" />
      </form>
      <template #footer><UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" :form="formId" :loading="saving">{{ t('reports.ads.form.save') }}</UiButton></template>
    </UiModal>
  </section>
</template>
