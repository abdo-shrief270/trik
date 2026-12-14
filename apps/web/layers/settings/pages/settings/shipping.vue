<script setup lang="ts">
import { useOpsError } from '../../../orders/composables/useOrderOps'
import { DELIVERY_STATUSES, courierBody, courierForm, validateCourierForm, type CourierErrors, type CourierForm } from '../../../orders/utils/ops'

// Shipping updates (#113, #114): which delivery statuses the customer hears about on WhatsApp, the templates used
// outside the 24-hour window, and the review request after delivery. Agents see it (couriers.settings.view); owners
// and admins change it (couriers.settings.manage).
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const explain = useOpsError()
const { can, loaded } = usePermissions()
useHead({ title: () => `${t('shipping.title')} · ${t('brand.name')}` })

const form = ref<CourierForm>(courierForm(null))
const errors = ref<CourierErrors>({})
const serverError = ref('')
const tried = ref(false)
const saving = ref(false)
const readOnly = computed(() => loaded.value && !can('couriers.settings.manage'))

const { data, status, error, refresh } = useAsyncData(
  () => `couriers-settings:${session.workspaceId}`,
  async () => {
    const api = useApi()
    const [settings, numbers] = await Promise.all([
      call(api.GET('/couriers/settings', { params: inWorkspace() })),
      call(api.GET('/whatsapp/numbers', { params: inWorkspace() })).then((r) => r.data ?? []).catch(() => []),
    ])
    return { settings: settings.data ?? {}, numbers }
  },
  { watch: [() => session.workspaceId] },
)
watch(data, (d) => d && (form.value = courierForm(d.settings)), { immediate: true })
const loadProblem = computed(() => {
  const e: unknown = error.value?.cause ?? error.value
  return e instanceof ApiError ? e : null
})
// Where orders are not rolled out yet the API answers 404: say so instead of "not found".
const unavailable = computed(() => loadProblem.value?.status === 404)

// Approved templates of the number the updates go from (the chosen one, else the first connected).
const numberId = computed(() => form.value.numberId || data.value?.numbers[0]?.id || null)
const { data: templates } = useAsyncData(
  () => `templates:${numberId.value}`,
  async () => {
    if (!numberId.value) return []
    try {
      const res = await call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: numberId.value } } }))
      return (res.data ?? []).filter((tpl) => tpl.status?.toUpperCase() === 'APPROVED')
    } catch {
      return []
    }
  },
  { watch: [numberId], default: () => [] },
)
const numberOptions = computed(() => [{ value: '', label: t('shipping.numberAuto') }, ...(data.value?.numbers ?? []).map((n) => ({ value: n.id ?? '', label: n.display_phone_number ?? n.verified_name ?? n.external_id ?? '' }))])
/** The approved templates in the chosen language, plus the saved name (it may be waiting for approval). */
const templateOptions = (current: string) => {
  const names = [...new Set(templates.value.filter((tpl) => tpl.language === form.value.language).map((tpl) => tpl.name ?? '').filter(Boolean))]
  if (current && !names.includes(current)) names.unshift(current)
  return [{ value: '', label: t('shipping.noTemplate') }, ...names.map((n) => ({ value: n, label: n }))]
}
const languageOptions = computed(() => {
  const codes = [...new Set(['ar', 'en', form.value.language, ...templates.value.map((tpl) => tpl.language ?? '')].filter(Boolean))]
  return codes.map((c) => ({ value: c, label: c === 'ar' ? t('shipping.lang.ar') : c === 'en' ? t('shipping.lang.en') : c }))
})
const delayHint = computed(() => {
  const n = Number(form.value.review.delayHours)
  return Number.isInteger(n) && n >= 1 && n <= 168 ? t(`shipping.review.after.${pluralForm(n, locale.value)}`, { n }) : t('shipping.review.delayHint')
})

watch(form, () => {
  if (tried.value) errors.value = validateCourierForm(form.value)
}, { deep: true })
const err = (k: keyof CourierErrors) => (errors.value[k] ? t(`shipping.err.${errors.value[k]}`) : undefined)

const root = ref<HTMLFormElement | null>(null)
async function save() {
  if (saving.value) return
  tried.value = true
  serverError.value = ''
  errors.value = validateCourierForm(form.value)
  if (Object.keys(errors.value).length) {
    await nextTick()
    focusFirstInvalid(root.value ?? document)
    return
  }
  saving.value = true
  try {
    const res = await call(useApi().PUT('/couriers/settings', { params: inWorkspace(), body: courierBody(form.value) }))
    if (res.data) form.value = courierForm(res.data)
    tried.value = false
    toast.success(t('shipping.saved'))
  } catch (e) {
    serverError.value = explain(e)
    toast.error(serverError.value)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsFrame>
    <header>
      <h2 class="flex items-center gap-1 text-2xl font-bold">{{ t('shipping.title') }}<UiHelp :title="t('shipping.title')" :text="t('help.shippingUpdates.body')" :href="helpUrl('shipping-updates', locale)" /></h2>
      <p class="mt-1 text-body text-muted">{{ t('shipping.sub') }}</p>
    </header>

    <UiSkeleton v-if="status === 'pending' && !data" class="mt-6 h-64 w-full" />
    <UiEmptyState v-else-if="unavailable" class="mt-6" icon="truck" :title="t('shipping.unavailable.title')" :body="t('shipping.unavailable.body')" />
    <UiErrorState v-else-if="error" class="mt-6" :message="loadProblem ? explain(loadProblem) : t('errors.generic')" :request-id="loadProblem?.problem.requestId" @retry="refresh()" />

    <form v-else ref="root" class="mt-6 space-y-6" novalidate @submit.prevent="save">
      <UiAlert v-if="readOnly" tone="info">{{ t('shipping.readOnly') }}</UiAlert>
      <UiAlert v-if="!data?.numbers.length" tone="warning" :title="t('shipping.noNumber.title')">
        {{ t('shipping.noNumber.body') }}
        <template #action><UiButton to="/settings/whatsapp" size="sm" variant="secondary">{{ t('settingsNav.whatsapp') }}</UiButton></template>
      </UiAlert>

      <fieldset :disabled="readOnly" class="min-w-0 space-y-6">
        <!-- Sending -->
        <UiCard :title="t('shipping.sending.title')" :description="t('shipping.sending.sub')" :level="3">
          <div class="grid gap-5 sm:grid-cols-2">
            <UiSelect v-model="form.numberId" :label="t('shipping.number')" :options="numberOptions" :hint="t('shipping.numberHint')" :disabled="readOnly" />
            <UiSelect v-model="form.language" :label="t('shipping.language')" :options="languageOptions" :hint="t('shipping.languageHint')" :error="err('language')" :disabled="readOnly" />
          </div>
        </UiCard>

        <!-- One row per delivery status -->
        <UiCard :title="t('shipping.updates.title')" :description="t('shipping.updates.sub')" :level="3">
          <template #help><UiHelp :title="t('help.window.title')" :text="t('shipping.updates.help')" :href="helpUrl('message-window', locale)" /></template>
          <ul class="divide-y divide-line">
            <li v-for="id in DELIVERY_STATUSES" :key="id" class="grid gap-3 py-4 first:pt-0 last:pb-0 md:grid-cols-[minmax(0,1fr)_minmax(0,16rem)] md:items-start md:gap-6">
              <UiSwitch v-model="form.updates[id].enabled" :label="t(`ops.delivery.${id}`)" :description="t(`shipping.updates.when.${id}`)" :disabled="readOnly" />
              <UiSelect v-model="form.updates[id].template" :label="t('shipping.template', { status: t(`ops.delivery.${id}`) })" :options="templateOptions(form.updates[id].template)" :error="err(`template.${id}`)" :disabled="readOnly || !form.updates[id].enabled" />
            </li>
          </ul>
          <template #footer><p class="text-sm text-muted">{{ t('shipping.updates.variables') }}</p></template>
        </UiCard>

        <!-- The review request -->
        <UiCard :title="t('shipping.review.title')" :description="t('shipping.review.sub')" :level="3">
          <template #help><UiHelp :title="t('shipping.review.title')" :text="t('help.reviewRequest.body')" :href="helpUrl('review-request', locale)" /></template>
          <div class="space-y-5">
            <UiSwitch v-model="form.review.enabled" :label="t('shipping.review.enabled')" :description="t('shipping.review.enabledHint')" :disabled="readOnly" />
            <div class="grid gap-5 sm:grid-cols-2">
              <UiInput v-model="form.review.delayHours" type="number" inputmode="numeric" dir="ltr" min="1" max="168" step="1" :label="t('shipping.review.delay')" :suffix="t('shipping.review.hours')" :hint="delayHint" :error="err('delay')" :disabled="readOnly || !form.review.enabled" />
              <UiSelect v-model="form.review.template" :label="t('shipping.review.template')" :options="templateOptions(form.review.template)" :hint="t('shipping.review.templateHint')" :error="err('template.review')" :disabled="readOnly || !form.review.enabled" />
            </div>
            <UiInput v-model="form.review.link" type="url" inputmode="url" dir="ltr" placeholder="https://" :maxlength="500" :label="t('shipping.review.link')" :hint="t('shipping.review.linkHint')" :error="err('link')" :disabled="readOnly || !form.review.enabled" />
          </div>
        </UiCard>
      </fieldset>

      <UiAlert v-if="serverError" tone="danger" live="assertive">{{ serverError }}</UiAlert>
      <UiAlert v-else-if="tried && Object.keys(errors).length" tone="danger" live="assertive">{{ t('create.fixErrors') }}</UiAlert>
      <div v-if="!readOnly" class="flex justify-end"><UiButton type="submit" size="lg" :loading="saving">{{ t('shipping.save') }}</UiButton></div>
    </form>
  </SettingsFrame>
</template>
