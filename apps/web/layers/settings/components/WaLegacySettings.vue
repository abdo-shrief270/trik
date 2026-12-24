<script setup lang="ts">
import type { components } from '~/types/api'
import { canUseOwnApp } from '../utils/ownMetaApp'
import {
  CONFIRMATION_PRESET,
  TEMPLATE_NAME,
  bodyVariables,
  providerName,
  templateBody,
  templatePayload,
  templateTone,
  type Provider,
  type TemplateDraft,
} from '../utils/whatsapp'

type WaNumber = components['schemas']['WhatsAppNumber']
type Template = components['schemas']['Template']

/** Settings › WhatsApp as it was before "Connect WhatsApp": shown where the `whatsapp_onboarding` feature is off. */
const { t, locale } = useI18n()
const toast = useToast()
const { can } = usePermissions()
const confirm = useConfirm()

const { optIn } = useFeatures()
const canManage = computed(() => can('whatsapp.numbers.manage'))
const canTemplates = computed(() => can('whatsapp.templates.view'))
const canEditTemplates = computed(() => can('whatsapp.templates.manage'))

function fail(e: unknown) {
  const code = e instanceof ApiError ? e.code : ''
  toast.error(t(code && WA_ERRORS.has(code) ? `whatsapp.errors.${code}` : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
}
const WA_ERRORS = new Set(['provider-rejected', 'number-already-connected', 'number-connected-elsewhere', 'number-disconnected'])

// ---- numbers
const { data: numbers, refresh: refreshNumbers, status } = useAsyncData('wa-numbers', async (): Promise<WaNumber[]> =>
  (await call(useApi().GET('/whatsapp/numbers', { params: inWorkspace() }))).data ?? [],
)
const active = computed(() => (numbers.value ?? []).filter((n) => n.status === 'active'))
const label = (n: WaNumber) => n.display_phone_number || n.external_id || '—'

const connectOpen = ref(false)
const form = reactive({ provider: '360dialog' as Provider, api_key: '', external_id: '', waba_id: '', access_token: '', display_phone_number: '' })
const formErrors = reactive<Record<string, string | undefined>>({})
const connecting = ref(false)
const connected = ref<WaNumber | null>(null)
// a number on the seller's own Meta app: its own dialog (WaOwnApp), for a new number too
const ownApp = computed(() => optIn('own_meta_app'))
const ownTarget = ref<string | null>(null)
const viaOwnApp = computed(() => ownApp.value && form.provider === 'meta_cloud')
const providers = computed(() => [
  { value: '360dialog', label: t('whatsapp.providers.360dialog') },
  { value: 'meta_cloud', label: t('whatsapp.providers.meta_cloud') },
])

function openConnect() {
  Object.assign(form, { provider: '360dialog', api_key: '', external_id: '', waba_id: '', access_token: '', display_phone_number: '' })
  for (const k of Object.keys(formErrors)) formErrors[k] = undefined
  connected.value = null
  connectOpen.value = true
}

async function connect() {
  if (viaOwnApp.value) {
    connectOpen.value = false
    ownTarget.value = 'new'
    return
  }
  for (const k of Object.keys(formErrors)) formErrors[k] = undefined
  const required = form.provider === '360dialog' ? ['api_key', 'external_id'] : ['external_id', 'waba_id', 'access_token']
  for (const k of required) if (!(form as Record<string, string>)[k]?.trim()) formErrors[k] = t('forms.required')
  if (Object.values(formErrors).some(Boolean)) return
  connecting.value = true
  try {
    const res = await call(useApi().POST('/whatsapp/numbers', {
      params: inWorkspace(),
      body: {
        provider: form.provider,
        external_id: form.external_id.trim(),
        waba_id: form.waba_id.trim() || null,
        display_phone_number: form.display_phone_number.trim() || null,
        credentials: form.provider === '360dialog' ? { api_key: form.api_key.trim() } : { access_token: form.access_token.trim() },
      },
    }))
    await refreshNumbers()
    connected.value = (numbers.value ?? []).find((n) => n.id === res.data?.id) ?? null
    toast.success(t('whatsapp.connected'))
    if (form.provider === '360dialog') connectOpen.value = false
  } catch (e) {
    if (e instanceof ApiError && e.status === 422 && e.problem.errors) {
      for (const k of ['external_id', 'waba_id', 'api_key', 'access_token']) {
        const msg = e.field(k) ?? e.field(`credentials.${k}`)
        formErrors[k] = msg ? t('whatsapp.errors.field') : undefined
      }
    } else fail(e)
  } finally {
    connecting.value = false
  }
}

const disconnecting = ref<WaNumber | null>(null)
const disconnectOpen = computed({ get: () => !!disconnecting.value, set: (v) => { if (!v) disconnecting.value = null } })
const disconnectBusy = ref(false)
async function disconnect() {
  if (!disconnecting.value?.id) return
  disconnectBusy.value = true
  try {
    await call(useApi().DELETE('/whatsapp/numbers/{number}', { params: { ...inWorkspace(), path: { number: disconnecting.value.id } } }))
    toast.success(t('whatsapp.disconnected', { number: label(disconnecting.value) }))
    disconnecting.value = null
    await refreshNumbers()
  } catch (e) {
    fail(e)
  } finally {
    disconnectBusy.value = false
  }
}

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    toast.success(t('whatsapp.copied'))
  } catch {
    toast.error(t('errors.generic'))
  }
}

// ---- templates (per active number)
const templateNumber = ref<string | null>(null)
watch(active, (list) => {
  if (!list.some((n) => n.id === templateNumber.value)) templateNumber.value = list[0]?.id ?? null
}, { immediate: true })

const { data: templates, refresh: refreshTemplates, status: templatesStatus, error: templatesError } = useAsyncData(
  'wa-templates',
  async (): Promise<Template[]> => {
    if (!templateNumber.value || !canTemplates.value) return []
    return (await call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: templateNumber.value } } }))).data ?? []
  },
  { watch: [templateNumber] },
)

const templateOpen = ref(false)
const draft = reactive<TemplateDraft>({ name: '', language: 'ar', category: 'utility', body: '', footer: '', buttons: ['', '', ''], examples: [] })
const draftErrors = reactive<{ name?: string; body?: string }>({})
const saving = ref(false)
const variables = computed(() => bodyVariables(draft.body))
watch(() => variables.value.count, (n) => {
  while (draft.examples.length < n) draft.examples.push('')
})

function openTemplate(preset?: 'ar' | 'en') {
  const base = preset ? CONFIRMATION_PRESET[preset] : { name: '', body: '', footer: '', buttons: ['', '', ''], examples: [] }
  Object.assign(draft, { language: preset ?? (locale.value === 'en' ? 'en' : 'ar'), category: 'utility', ...base, buttons: [...base.buttons, '', '', ''].slice(0, 3), examples: [...base.examples] })
  draftErrors.name = draftErrors.body = undefined
  templateOpen.value = true
}

async function saveTemplate() {
  draftErrors.name = TEMPLATE_NAME.test(draft.name) ? undefined : t('whatsapp.templates.nameRule')
  draftErrors.body = !draft.body.trim() ? t('forms.required') : variables.value.error ? t(`whatsapp.templates.variables.${variables.value.error}`, { vars: '{{1}}, {{2}}, {{3}}…' }) : undefined
  if (draftErrors.name || draftErrors.body || !templateNumber.value) return
  saving.value = true
  try {
    await call(useApi().POST('/whatsapp/numbers/{number}/templates', {
      params: { ...inWorkspaceOnce(), path: { number: templateNumber.value } },
      body: templatePayload(draft),
    }))
    templateOpen.value = false
    toast.success(t('whatsapp.templates.submitted'))
    await refreshTemplates()
  } catch (e) {
    fail(e)
  } finally {
    saving.value = false
  }
}

const deleting = ref<string | null>(null)
async function deleteTemplate(tpl: Template) {
  if (!templateNumber.value || !tpl.name || deleting.value) return
  // it goes from WhatsApp too, in every language with this name, and the rules that use it stop: asked first
  if (!(await confirm({ title: t('whatsapp.manager.deleteTitle', { name: tpl.name }), body: t('whatsapp.manager.deleteSent'), confirmLabel: t('whatsapp.manager.delete'), tone: 'danger' }))) return
  deleting.value = tpl.name
  try {
    await call(useApi().DELETE('/whatsapp/numbers/{number}/templates/{name}', { params: { ...inWorkspaceOnce(), path: { number: templateNumber.value, name: tpl.name } } }))
    toast.success(t('whatsapp.manager.deleted'))
    await refreshTemplates()
  } catch (e) {
    fail(e)
  } finally {
    deleting.value = null
  }
}

// literal {{n}} can't sit in the copy (vue-i18n reads braces) or in a template mustache: built here
const VARS_HINT = '{{1}}, {{2}}…'
const exampleLabel = (i: number) => t('whatsapp.templates.example', { v: `{{${i}}}` })

// UiSelect takes a string; templateNumber is null until a number is active
const templateNumberValue = computed({ get: () => templateNumber.value ?? '', set: (v: string) => (templateNumber.value = v || null) })

const numberOptions = computed(() => active.value.map((n) => ({ value: n.id ?? '', label: label(n) })))
const languageOptions = computed(() => [{ value: 'ar', label: 'العربية' }, { value: 'en', label: 'English' }])
const categoryOptions = computed(() => [
  { value: 'utility', label: t('whatsapp.templates.categories.utility') },
  { value: 'marketing', label: t('whatsapp.templates.categories.marketing') },
])
</script>

<template>
  <div>
    <section class="rounded-card border border-line bg-surface" aria-labelledby="wa-numbers">
      <header class="flex flex-wrap items-start justify-between gap-4 px-4 pt-3">
        <div class="max-w-lg">
          <h2 id="wa-numbers" class="text-title font-semibold">{{ t('whatsapp.numbers') }}</h2>
          <p class="mt-1 text-muted">{{ t('whatsapp.numbersSub') }}</p>
        </div>
        <UiButton v-if="canManage" @click="openConnect"><UiIcon name="plus" :size="16" />{{ t('whatsapp.connect') }}</UiButton>
      </header>

      <div v-if="status === 'pending' && !numbers" class="space-y-3 p-6"><UiSkeleton v-for="n in 2" :key="n" class="h-14" /></div>
      <p v-else-if="!(numbers ?? []).length" class="px-4 py-4 text-muted">{{ t('whatsapp.none') }}</p>
      <ul v-else class="mt-4 divide-y divide-line">
        <li v-if="(numbers ?? []).some((n) => n.needs_own_app)" class="flex flex-col gap-3 px-4 pb-4"><WaOwnAppNotice :numbers="numbers ?? []" :can-manage="canManage" @open="ownTarget = $event" /></li>
        <li v-for="n in numbers" :key="n.id" class="flex flex-wrap items-center gap-3 px-4 py-3">
          <span class="grid size-10 place-items-center rounded-full bg-surface-sunken"><UiIcon name="phone" :size="20" /></span>
          <div class="min-w-40 flex-1">
            <p class="truncate font-semibold" dir="ltr">{{ label(n) }}</p>
            <p class="truncate text-caption text-muted">{{ [n.verified_name, providerName(n.provider ?? '')].filter(Boolean).join(' · ') }}</p>
          </div>
          <UiChip :tone="CHIP[n.status === 'active' ? 'success' : 'neutral'] ?? 'mute'">{{ t(`whatsapp.status.${n.status === 'active' ? 'active' : 'disconnected'}`) }}</UiChip>
          <UiChip v-if="n.own_app && n.status === 'active'" :tone="n.own_app.state === 'receiving' ? 'ok' : 'warn'">{{ t(`whatsapp.ownApp.chip.${n.own_app.state}`) }}</UiChip>
          <UiButton v-if="canManage && ownApp && !n.needs_own_app && canUseOwnApp(n)" variant="ghost" size="sm" data-own-app-open @click="ownTarget = n.id ?? null">{{ t('whatsapp.ownApp.open') }}</UiButton>
          <UiButton v-if="canManage && n.status === 'active'" variant="ghost" size="sm" @click="disconnecting = n">{{ t('whatsapp.disconnect') }}</UiButton>
        </li>
      </ul>
    </section>

    <section v-if="canTemplates && active.length" class="mt-6 rounded-card border border-line bg-surface" aria-labelledby="wa-templates">
      <header class="flex flex-wrap items-start justify-between gap-4 px-4 pt-3">
        <div class="max-w-lg">
          <h2 id="wa-templates" class="flex items-center gap-1 text-title font-semibold">{{ t('whatsapp.templates.title') }}<UiHelp :title="t('help.templateStatus.title')" :text="t('help.templateStatus.body')" :href="helpUrl('template-status', locale)" /></h2>
          <p class="mt-1 text-muted">{{ t('whatsapp.templates.sub') }}</p>
        </div>
        <div v-if="canEditTemplates" class="flex flex-wrap gap-2">
          <UiButton variant="secondary" @click="openTemplate(locale === 'en' ? 'en' : 'ar')">{{ t('whatsapp.templates.addConfirmation') }}</UiButton>
          <UiButton @click="openTemplate()"><UiIcon name="plus" :size="16" />{{ t('whatsapp.templates.new') }}</UiButton>
        </div>
      </header>
      <div v-if="active.length > 1" class="max-w-xs px-4 pt-3">
        <UiSelect v-model="templateNumberValue" :label="t('whatsapp.templates.number')" :options="numberOptions" />
      </div>

      <div v-if="templatesStatus === 'pending'" class="space-y-3 p-6"><UiSkeleton v-for="n in 2" :key="n" class="h-14" /></div>
      <p v-else-if="templatesError" class="px-4 py-4 text-danger">{{ t('whatsapp.templates.loadFailed') }}</p>
      <p v-else-if="!(templates ?? []).length" class="px-4 py-4 text-muted">{{ t('whatsapp.templates.none') }}</p>
      <ul v-else class="mt-4 divide-y divide-line">
        <li v-for="tpl in templates" :key="`${tpl.name}-${tpl.language}`" class="flex flex-wrap items-start gap-3 px-4 py-3">
          <div class="min-w-0 flex-1">
            <p class="font-semibold" dir="ltr">{{ tpl.name }} <span class="text-caption font-normal text-muted">· {{ tpl.language }} · {{ tpl.category?.toLowerCase() }}</span></p>
            <p class="mt-1 line-clamp-2 text-caption text-muted" dir="auto">{{ templateBody(tpl.components as Record<string, unknown>[]) }}</p>
          </div>
          <UiChip :tone="CHIP[templateTone(tpl.status ?? '')] ?? 'mute'">{{ t(`whatsapp.templates.status.${templateTone(tpl.status ?? '')}`) }}</UiChip>
          <UiButton v-if="canEditTemplates" variant="ghost" size="sm" :loading="deleting === tpl.name" :aria-label="t('whatsapp.templates.delete', { name: tpl.name })" data-delete-template @click="deleteTemplate(tpl)">
            <UiIcon name="trash" :size="16" />
          </UiButton>
        </li>
      </ul>
    </section>

    <UiModal v-model="connectOpen" :title="t('whatsapp.connectTitle')">
      <div v-if="connected" class="space-y-4">
        <p class="flex items-start gap-2 rounded-control bg-success-bg px-4 py-3 text-success" role="status"><UiIcon name="check" :size="16" class="mt-0.5" />{{ t('whatsapp.connected') }}</p>
        <p >{{ t('whatsapp.metaWebhook') }}</p>
        <p class="rounded-control border border-line bg-surface-sunken px-3 py-2 font-mono text-caption break-all" dir="ltr">{{ connected.webhook_url }}</p>
        <UiButton variant="secondary" @click="copy(connected.webhook_url ?? '')"><UiIcon name="copy" :size="16" />{{ t('whatsapp.copy') }}</UiButton>
      </div>
      <form v-else id="wa-connect" class="space-y-5" novalidate @submit.prevent="connect">
        <UiSelect v-model="form.provider" :label="t('whatsapp.provider')" :options="providers" />
        <p class="text-caption text-muted">{{ t(viaOwnApp ? 'whatsapp.ownApp.intro.new' : `whatsapp.help.${form.provider}`) }}</p>
        <template v-if="form.provider === '360dialog'">
          <UiInput v-model="form.api_key" :label="t('whatsapp.fields.api_key')" type="password" autocomplete="off" dir="ltr" :error="formErrors.api_key" />
          <UiInput v-model="form.external_id" :label="t('whatsapp.fields.channel_id')" autocomplete="off" dir="ltr" :error="formErrors.external_id" />
        </template>
        <template v-else-if="!viaOwnApp">
          <UiInput v-model="form.external_id" :label="t('whatsapp.fields.phone_number_id')" inputmode="numeric" autocomplete="off" dir="ltr" :error="formErrors.external_id" />
          <UiInput v-model="form.waba_id" :label="t('whatsapp.fields.waba_id')" inputmode="numeric" autocomplete="off" dir="ltr" :error="formErrors.waba_id" />
          <UiInput v-model="form.access_token" :label="t('whatsapp.fields.access_token')" type="password" autocomplete="off" dir="ltr" :error="formErrors.access_token" />
        </template>
        <UiInput v-if="!viaOwnApp" v-model="form.display_phone_number" :label="t('whatsapp.fields.display')" :hint="t('whatsapp.fields.displayHint')" type="tel" autocomplete="off" dir="ltr" />
      </form>
      <template #footer>
        <UiButton v-if="connected" @click="connectOpen = false">{{ t('whatsapp.done') }}</UiButton>
        <template v-else>
          <UiButton variant="ghost" @click="connectOpen = false">{{ t('ui.cancel') }}</UiButton>
          <UiButton type="submit" form="wa-connect" :loading="connecting">{{ t(viaOwnApp ? 'whatsapp.ownApp.next' : 'whatsapp.connect') }}</UiButton>
        </template>
      </template>
    </UiModal>

    <WaOwnApp v-if="canManage && ownApp" v-model="ownTarget" :numbers="numbers ?? []" @refresh="refreshNumbers" />

    <UiModal v-model="disconnectOpen" size="sm" :title="t('whatsapp.disconnectTitle', { number: disconnecting ? label(disconnecting) : '' })">
      <p >{{ t('whatsapp.disconnectBody') }}</p>
      <template #footer>
        <UiButton variant="ghost" @click="disconnecting = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton variant="danger" :loading="disconnectBusy" @click="disconnect">{{ t('whatsapp.disconnect') }}</UiButton>
      </template>
    </UiModal>

    <UiModal v-model="templateOpen" :title="t('whatsapp.templates.newTitle')" size="lg">
      <form id="wa-template" class="space-y-5" novalidate @submit.prevent="saveTemplate">
        <div class="grid gap-4 sm:grid-cols-3">
          <UiInput v-model="draft.name" :label="t('whatsapp.templates.name')" :hint="t('whatsapp.templates.nameRule')" autocomplete="off" dir="ltr" :error="draftErrors.name" class="sm:col-span-3" />
          <UiSelect v-model="draft.language" :label="t('whatsapp.templates.language')" :options="languageOptions" />
          <UiSelect v-model="draft.category" :label="t('whatsapp.templates.category')" :options="categoryOptions" class="sm:col-span-2" />
        </div>
        <div class="flex flex-col gap-1.5">
          <label for="wa-body" class="text-caption font-semibold">{{ t('whatsapp.templates.body') }}</label>
          <textarea
            id="wa-body"
            v-model="draft.body"
            rows="4"
            dir="auto"
            :aria-invalid="!!draftErrors.body || undefined"
            aria-describedby="wa-body-hint"
            class="w-full rounded-control border bg-surface px-3.5 py-2.5 outline-none focus:border-indigo focus:shadow-[0_0_0_4px_rgb(79_59_240/.14)]"
            :class="draftErrors.body ? 'border-danger' : 'border-line'"
          />
          <p id="wa-body-hint" class="text-caption" :class="draftErrors.body ? 'text-danger' : 'text-muted'">{{ draftErrors.body ?? t('whatsapp.templates.bodyHint', { vars: VARS_HINT }) }}</p>
        </div>
        <div v-if="variables.count" class="grid gap-3 sm:grid-cols-3">
          <UiInput v-for="i in variables.count" :key="i" v-model="draft.examples[i - 1]" :label="exampleLabel(i)" dir="auto" />
        </div>
        <UiInput v-model="draft.footer" :label="t('whatsapp.templates.footer')" dir="auto" />
        <fieldset>
          <legend class="text-caption font-semibold">{{ t('whatsapp.templates.buttons') }}</legend>
          <div class="mt-2 grid gap-3 sm:grid-cols-3">
            <UiInput v-for="i in 3" :key="i" v-model="draft.buttons[i - 1]" :label="t('whatsapp.templates.button', { n: i })" dir="auto" />
          </div>
        </fieldset>
      </form>
      <template #footer>
        <UiButton variant="ghost" @click="templateOpen = false">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="wa-template" :loading="saving">{{ t('whatsapp.templates.submit') }}</UiButton>
      </template>
    </UiModal>
  </div>
</template>
