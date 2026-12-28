<script setup lang="ts">
import type { components } from '~/types/api'
import { isOpenCredential, missingCredentials } from '../utils/shipping'

/**
 * The end panel of a connected account: a courier (S17) or a payment gateway (S18). Its label, its credentials (write
 * only: Trik checks them with the provider and never shows them again), the default, and the address and secret of its
 * webhook. `account: null` connects a new one, of a provider that isn't connected yet.
 */
type Account = components['schemas']['CourierAccount'] | components['schemas']['PaymentAccount']
export interface Provider { key?: string; name?: string; capabilities?: string[]; credentials?: string[] }
const props = defineProps<{ kind: 'courier' | 'gateway'; account: Account | null; providers: Provider[]; mayEdit: boolean }>()
const emit = defineEmits<{ close: []; saved: [account: Account]; removed: [id: string]; dirty: [boolean] }>()
const { t, te } = useI18n()
const confirm = useConfirm()
const toast = useToast()

const provider = ref(props.account?.provider ?? props.providers[0]?.key ?? '')
const spec = computed(() => props.providers.find((p) => p.key === provider.value))
/** Connected, and waiting for its secret to be read: meanwhile the list has it, and `providers` no longer does. */
const pendingSaved = shallowRef<Account | null>(null)
const name = computed(() => props.account?.name ?? pendingSaved.value?.name ?? spec.value?.name ?? provider.value)
const fields = computed(() => spec.value?.credentials ?? [])
const label = ref(props.account?.label ?? '')
const isDefault = ref(props.account?.is_default ?? false)
const replacing = ref(!props.account)
const credentials = ref<Record<string, string>>({})
watch(provider, () => { credentials.value = {} })
const typed = computed(() => Object.values(credentials.value).some((v) => v.trim()))
const dirty = computed(() => typed.value || label.value !== (props.account?.label ?? '') || isDefault.value !== (props.account?.is_default ?? false))
watch(dirty, (v) => emit('dirty', v))
const errors = ref<Record<string, string>>({})
const fieldLabel = (key: string) => (te(`connect.fields.${key}`) ? t(`connect.fields.${key}`) : key)

const { busy, run, message } = useSettingsAction()
const problem = ref('')
const secret = ref<string | null>(null)
const once = inWorkspaceOnce()
function explain(e: unknown): true {
  problem.value = e instanceof ApiError && te(`connect.errors.${e.code}`) ? t(`connect.errors.${e.code}`, { name: name.value }) : message(e)
  return true
}
async function save() {
  errors.value = {}
  problem.value = ''
  if (replacing.value && (!props.account || typed.value)) for (const f of missingCredentials(fields.value, credentials.value)) errors.value[f] = t('forms.required')
  if (Object.keys(errors.value).length) return void nextTick(() => focusFirstInvalid(document))
  const sent = replacing.value && typed.value ? { credentials: Object.fromEntries(fields.value.map((f) => [f, credentials.value[f]!.trim()])) } : {}
  await run('save', async () => {
    const api = useApi()
    let saved: Account
    if (props.account) {
      const params = { ...inWorkspace(), path: { account: props.account.id } }
      const body = { ...(label.value.trim() && label.value !== props.account.label ? { label: label.value.trim() } : {}), ...(isDefault.value && !props.account.is_default ? { is_default: true } : {}), ...sent }
      saved = (props.kind === 'courier' ? await call(api.PATCH('/couriers/accounts/{account}', { params, body })) : await call(api.PATCH('/payments/accounts/{account}', { params, body }))).data
    } else {
      const body = { provider: provider.value, label: label.value.trim() || null, credentials: sent.credentials ?? {}, is_default: isDefault.value }
      saved = (props.kind === 'courier' ? await call(api.POST('/couriers/accounts', { params: once, body })) : await call(api.POST('/payments/accounts', { params: once, body }))).data
    }
    credentials.value = {}
    emit('dirty', false)
    // connecting returns the webhook secret, this once
    if (saved.webhook_secret) { secret.value = saved.webhook_secret; pendingSaved.value = saved } else emit('saved', saved)
  }, t(props.account ? 'settingsUi.saved' : 'connect.connected', { name: name.value }), explain)
}
// the panel is replaced when the list takes the new account, so the secret is read first
watch(secret, (v) => {
  if (v !== null || !pendingSaved.value) return
  emit('saved', { ...pendingSaved.value, webhook_secret: undefined })
  pendingSaved.value = null
})
async function rotate() {
  const account = props.account
  if (!account || !(await confirm({ title: t('connect.rotateTitle'), body: t('connect.rotateBody', { name: name.value }), confirmLabel: t('connect.rotate'), tone: 'danger' }))) return
  await run('rotate', async () => {
    const params = { ...inWorkspace(), path: { account: account.id } }
    const body = { rotate_webhook_secret: true }
    const res = props.kind === 'courier' ? await call(useApi().PATCH('/couriers/accounts/{account}', { params, body })) : await call(useApi().PATCH('/payments/accounts/{account}', { params, body }))
    secret.value = res.data.webhook_secret ?? null
  }, undefined, explain)
}
async function disconnect() {
  const account = props.account
  if (!account || !(await confirm({ title: t('connect.disconnectTitle', { name: name.value }), body: t(`connect.disconnectBody.${props.kind}`), confirmLabel: t('connect.disconnect'), tone: 'danger' }))) return
  await run('disconnect', async () => {
    const params = { ...inWorkspace(), path: { account: account.id } }
    if (props.kind === 'courier') await call(useApi().DELETE('/couriers/accounts/{account}', { params }))
    else await call(useApi().DELETE('/payments/accounts/{account}', { params }))
    emit('dirty', false)
    emit('removed', account.id)
  }, t('connect.disconnected', { name: name.value }), explain)
}
async function copy() {
  try {
    await navigator.clipboard.writeText(props.account!.webhook_url)
    toast.success(t('settingsUi.secret.copied'))
  } catch {
    toast.error(t('settingsUi.secret.copyFailed'))
  }
}
const formId = useId() // more than one of these can be in the document
</script>

<template>
  <UiEndPanel :title="account ? name : t(`connect.new.${kind}`)" :subtitle="account?.label" @close="emit('close')">
    <UiAlert v-if="account?.last_error" tone="danger" :title="t('connect.lastErrorTitle', { name })">{{ te(`connect.errors.${account.last_error}`) ? t(`connect.errors.${account.last_error}`, { name }) : t('connect.lastErrorBody', { code: account.last_error }) }}</UiAlert>
    <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
    <SettingsCard :title="t('connect.account')" :level="3" padded>
      <form :id="formId" class="flex flex-col gap-3" novalidate autocomplete="off" @submit.prevent="save">
        <UiSelect v-if="!account" v-model="provider" :label="t(`connect.provider.${kind}`)" :options="providers.map((p) => ({ value: p.key ?? '', label: p.name ?? p.key ?? '' }))" />
        <UiInput v-model="label" :label="t('connect.label')" :hint="t('connect.labelHint')" maxlength="80" dir="auto" :disabled="!mayEdit" />
        <template v-if="replacing">
          <UiInput v-for="f in fields" :key="f" v-model="credentials[f]" :type="isOpenCredential(f) ? 'text' : 'password'" autocomplete="off" dir="ltr" :label="fieldLabel(f)" :error="errors[f]" :disabled="!mayEdit" data-private />
          <p class="text-caption text-muted">{{ t('connect.checked', { name }) }}</p>
        </template>
        <div v-else class="flex items-center justify-between gap-3">
          <div class="min-w-0"><p class="font-medium">{{ t('connect.keys') }}</p><p class="text-caption text-muted">{{ t('connect.keysHint') }}</p></div>
          <UiButton v-if="mayEdit" size="sm" variant="secondary" @click="replacing = true">{{ t('connect.replace') }}</UiButton>
        </div>
        <UiSwitch v-model="isDefault" :label="t(`connect.default.${kind}`)" :description="t(`connect.defaultHint.${kind}`)" :disabled="!mayEdit || account?.is_default" />
      </form>
    </SettingsCard>
    <SettingsCard v-if="account" :title="t(`connect.webhook.${kind}`)" :level="3" padded>
      <p class="text-caption text-muted">{{ t(`connect.webhookHint.${kind}`, { name }) }}</p>
      <code class="mt-2 block rounded-control border border-line bg-surface-sunken px-2.5 py-2 text-caption break-all" dir="ltr">{{ account.webhook_url }}</code>
      <div class="mt-2.5 flex flex-wrap gap-2">
        <UiButton size="sm" variant="secondary" @click="copy"><UiIcon name="copy" :size="14" />{{ t('settingsUi.secret.copy') }}</UiButton>
        <UiButton v-if="mayEdit" size="sm" variant="ghost" :loading="busy === 'rotate'" @click="rotate">{{ t('connect.rotate') }}</UiButton>
      </div>
    </SettingsCard>
    <template v-if="mayEdit" #footer>
      <UiButton size="sm" type="submit" :form="formId" :disabled="!!account && !dirty" :loading="busy === 'save'">{{ t(account ? 'connect.save' : 'connect.connect') }}</UiButton>
      <UiButton v-if="account" class="ms-auto" size="sm" variant="danger-quiet" :loading="busy === 'disconnect'" @click="disconnect">{{ t('connect.disconnect') }}</UiButton>
      <UiButton v-else size="sm" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
    </template>
    <SettingsSecret v-model="secret" :title="t('connect.secretTitle')" :label="t('connect.secret')" :note="t('connect.secretNote', { name })" />
  </UiEndPanel>
</template>
