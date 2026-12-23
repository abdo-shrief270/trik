<script setup lang="ts">
import { DELIVERY_STATUSES, type CourierErrors } from '../../orders/utils/ops'
import type { UpdatesForm } from '../utils/shipping'

/** S16, "Customer updates": which delivery statuses the customer hears about, the rescue of a failed delivery and the review request. Edits the page's form in place. */
const form = defineModel<UpdatesForm>({ required: true })
const props = defineProps<{ readOnly: boolean; errors: CourierErrors; refused?: Record<string, string> }>()
const { t, locale } = useI18n()
const { numbers } = useWhatsAppNumbers()
const { templates, options, known } = useApprovedTemplates(() => form.value.numberId)
const { enabled, optIn } = useFeatures()
/** Trik's page only where customers can open it; a shop that chose it before still sees its choice. */
const trikPage = computed(() => optIn('customer_pages'))
const showLink = computed(() => trikPage.value || form.value.trackingLink === 'trik')
/** Every message goes out in the one language above: one whose template isn't approved in it would be refused. */
const outOfLanguage = computed(() => (known.value ? updatesOutOfLanguage(form.value, templates.value, enabled('couriers')) : []))
const templateError = (id: string) => {
  if (props.errors[`template.${id}` as keyof CourierErrors]) return t('shipping.err.template')
  if (props.refused?.[id]) return props.refused[id]
  return outOfLanguage.value.includes(id) ? t('shipping.err.notInLanguage', { language: languageOptions.value.find((o) => o.value === form.value.language)?.label ?? form.value.language }) : undefined
}
const none = computed(() => t('shipping.noTemplate'))
const templateOptions = (current: string) => options(current, none.value, form.value.language)
const numberOptions = computed(() => [{ value: '', label: t('shipping.numberAuto') }, ...numbers.value.map((n) => ({ value: n.id ?? '', label: n.display_phone_number ?? n.verified_name ?? n.external_id ?? '' }))])
const languageOptions = computed(() => [...new Set(['ar', 'en', form.value.language, ...templates.value.map((tpl) => tpl.language ?? '')].filter(Boolean))].map((c) => ({ value: c, label: c === 'ar' ? t('shipping.lang.ar') : c === 'en' ? t('shipping.lang.en') : c })))
const delayHint = computed(() => {
  const n = Number(form.value.review.delayHours)
  return Number.isInteger(n) && n >= 1 && n <= 168 ? t(`shipping.review.after.${pluralForm(n, locale.value)}`, { n }) : t('shipping.review.delayHint')
})
</script>

<template>
  <SettingsCard id="updates" :title="t('shippingPage.updates')" :description="t('shipping.sending.sub')">
    <template #actions><UiHelp :title="t('help.window.title')" :text="t('shipping.updates.help')" :href="helpUrl('message-window', locale)" /></template>
    <div class="grid gap-3 px-4 py-3 sm:grid-cols-2">
      <UiSelect v-model="form.numberId" :label="t('shipping.number')" :options="numberOptions" :disabled="readOnly" />
      <UiSelect v-model="form.language" :label="t('shipping.language')" :options="languageOptions" :error="errors.language ? t(`shipping.err.${errors.language}`) : undefined" :disabled="readOnly" />
    </div>
    <ul class="divide-y divide-line-soft">
      <li v-for="id in DELIVERY_STATUSES" :key="id" class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-5 gap-y-2.5 px-4 py-2.5 md:grid-cols-[minmax(0,1fr)_auto_17rem]">
        <div class="min-w-0"><p class="font-medium">{{ t(`ops.delivery.${id}`) }}</p><p class="text-caption text-muted">{{ t(`shipping.updates.when.${id}`) }}</p></div>
        <UiSwitch v-model="form.updates[id].enabled" :label="t('shippingPage.tell', { status: t(`ops.delivery.${id}`) })" hide-label :disabled="readOnly" />
        <UiSelect v-model="form.updates[id].template" class="max-md:col-span-2" :label="t('shipping.template', { status: t(`ops.delivery.${id}`) })" hide-label :options="templateOptions(form.updates[id].template)" :error="templateError(id)" :disabled="readOnly || !form.updates[id].enabled" />
      </li>
    </ul>
    <SettingsRow v-if="showLink" :label="t('shippingPage.link.label')" :hint="t(form.trackingLink === 'trik' && !trikPage ? 'shippingPage.link.off' : `shippingPage.link.hint.${form.trackingLink}`)" auto data-tracking-link>
      <UiSegmented v-model="form.trackingLink" :label="t('shippingPage.link.label')" :options="[{ value: 'courier', label: t('shippingPage.link.courier'), disabled: readOnly }, { value: 'trik', label: t('shippingPage.link.trik'), disabled: readOnly || !trikPage }]" />
    </SettingsRow>
    <template #footer>{{ t('shipping.updates.variables') }}</template>
  </SettingsCard>

  <SettingsCard v-if="enabled('couriers')" :title="t('shippingPage.rescue.title')" :description="t('shippingPage.rescue.sub')">
    <SettingsRow :label="t('shippingPage.rescue.on')" :hint="t('shippingPage.rescue.onHint')" inline>
      <UiSwitch v-model="form.rescue.enabled" :label="t('shippingPage.rescue.on')" hide-label :disabled="readOnly" />
    </SettingsRow>
    <SettingsRow :label="t('shippingPage.rescue.template')" :hint="t('shippingPage.rescue.templateHint')">
      <UiSelect v-model="form.rescue.template" class="w-full" :label="t('shippingPage.rescue.template')" hide-label :options="templateOptions(form.rescue.template)" :error="templateError('rescue')" :disabled="readOnly || !form.rescue.enabled" />
    </SettingsRow>
    <SettingsRow :label="t('shippingPage.rescue.days')" :hint="t('shippingPage.rescue.daysHint')">
      <UiSelect v-model="form.rescue.days" class="w-full" :label="t('shippingPage.rescue.days')" hide-label :options="[1, 2, 3].map((n) => ({ value: String(n), label: dayCount(t, n, locale) }))" :disabled="readOnly || !form.rescue.enabled" />
    </SettingsRow>
  </SettingsCard>

  <SettingsCard :title="t('shipping.review.title')" :description="t('shippingPage.reviewSub')">
    <template #actions><UiHelp :title="t('shipping.review.title')" :text="t('help.reviewRequest.body')" :href="helpUrl('review-request', locale)" /></template>
    <SettingsRow :label="t('shipping.review.enabled')" inline>
      <UiSwitch v-model="form.review.enabled" :label="t('shipping.review.enabled')" hide-label :disabled="readOnly" />
    </SettingsRow>
    <SettingsRow :label="t('shipping.review.delay')" :hint="delayHint" auto>
      <UiInput :model-value="String(form.review.delayHours)" class="w-full md:w-32" type="number" inputmode="numeric" dir="ltr" min="1" max="168" step="1" :label="t('shipping.review.delay')" hide-label :suffix="t('shipping.review.hours')" :error="errors.delay ? t(`shipping.err.${errors.delay}`) : undefined" :disabled="readOnly || !form.review.enabled" @update:model-value="form.review.delayHours = String($event)" />
    </SettingsRow>
    <SettingsRow :label="t('shipping.review.template')" :hint="t('shipping.review.templateHint')">
      <UiSelect v-model="form.review.template" class="w-full" :label="t('shipping.review.template')" hide-label :options="templateOptions(form.review.template)" :error="templateError('review')" :disabled="readOnly || !form.review.enabled" />
    </SettingsRow>
    <SettingsRow :label="t('shipping.review.link')" :hint="t('shipping.review.linkHint')">
      <UiInput v-model="form.review.link" class="w-full" type="url" inputmode="url" dir="ltr" placeholder="https://" :maxlength="500" :label="t('shipping.review.link')" hide-label :error="errors.link ? t(`shipping.err.${errors.link}`) : undefined" :disabled="readOnly || !form.review.enabled" />
    </SettingsRow>
  </SettingsCard>
</template>
