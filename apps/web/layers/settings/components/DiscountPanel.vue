<script setup lang="ts">
import { discountBody, discountForm, discountPatch, validateDiscount, type Discount, type DiscountErrors } from '../utils/selling'

/** S19's end panel: one discount (#216), a code or an automatic one. Once orders used it, its code and kind stay. */
const props = defineProps<{ discount: Discount | null; mayEdit: boolean }>()
const emit = defineEmits<{ close: []; saved: [discount: Discount]; remove: [discount: Discount]; dirty: [boolean] }>()
const { t, locale } = useI18n()
const { currency, currencyKnown, timeZone } = useWorkspaceSettings()
const form = ref(discountForm(props.discount, currency.value, timeZone.value))
const original = ref(JSON.stringify(form.value))
const dirty = computed(() => JSON.stringify(form.value) !== original.value)
// amounts are written with the currency's decimals and days are the shop's: once both are known
watch([currency, timeZone], () => { if (!dirty.value) { form.value = discountForm(props.discount, currency.value, timeZone.value); original.value = JSON.stringify(form.value) } })
watch(dirty, (v) => emit('dirty', v))
const used = computed(() => (props.discount?.used_count ?? 0) > 0)
const locked = computed(() => !props.mayEdit || !!props.discount?.archived)
const errors = ref<DiscountErrors>({})
const err = (k: keyof DiscountErrors) => (errors.value[k] ? t(`discounts.errors.${errors.value[k]}`) : undefined)
const { busy, run, message } = useSettingsAction()
const problem = ref('')
const once = inWorkspaceOnce()
async function save() {
  errors.value = validateDiscount(form.value, currency.value)
  problem.value = ''
  if (Object.keys(errors.value).length) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    const res = props.discount
      ? await call(useApi().PATCH('/selling/discounts/{discount}', { params: { ...inWorkspace(), path: { discount: props.discount.id } }, body: discountPatch(form.value, props.discount, currency.value, timeZone.value) }))
      : await call(useApi().POST('/selling/discounts', { params: once, body: discountBody(form.value, null, currency.value, timeZone.value) }))
    emit('dirty', false)
    emit('saved', res.data)
  }, t('discounts.saved'), (e) => {
    if (e instanceof ApiError && e.code === 'discount-used') problem.value = t('discounts.usedHint')
    else if (e instanceof ApiError && e.problem.errors?.code) errors.value = { code: 'code' }
    else problem.value = e instanceof ApiError && /exists|taken/.test(e.code) ? t('discounts.errors.taken') : message(e)
    return true
  })
}
const mode = computed({ get: () => (form.value.automatic ? 'auto' : 'code'), set: (v: string) => { form.value.automatic = v === 'auto' } })
const subtitle = computed(() => (props.discount ? [t(props.discount.automatic ? 'discounts.automatic' : 'discounts.codeWord'), t('discounts.usedTimes', { n: formatNumber(props.discount.used_count, locale.value) }, props.discount.used_count)].join(' · ') : undefined))
</script>

<template>
  <UiEndPanel :title="discount?.name ?? t('discounts.new')" :subtitle="subtitle" @close="emit('close')">
    <UiAlert v-if="discount?.archived" tone="info">{{ t('discounts.archivedHint') }}</UiAlert>
    <CurrencyNotice />
    <SettingsCard :title="t('discounts.one')" :level="3" padded>
      <form id="discount-form" novalidate @submit.prevent="save">
        <fieldset :disabled="locked || !currencyKnown" class="flex flex-col gap-3">
          <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
          <UiInput v-model="form.name" :label="t('discounts.name')" :hint="t('discounts.nameHint')" maxlength="80" dir="auto" required :error="err('name')" />
          <div><p class="mb-1.5 text-caption font-medium">{{ t('discounts.how') }}</p><UiSegmented v-model="mode" :label="t('discounts.how')" :options="[{ value: 'code', label: t('discounts.withCode'), disabled: used || locked }, { value: 'auto', label: t('discounts.automatic'), disabled: used || locked }]" /></div>
          <UiInput v-if="!form.automatic" :model-value="form.code" :label="t('discounts.code')" :hint="used ? t('discounts.usedHint') : undefined" maxlength="40" dir="ltr" required :disabled="used || locked" :error="err('code')" @update:model-value="form.code = $event.toUpperCase()" />
          <p v-else class="text-caption text-muted">{{ t('discounts.autoHint') }}</p>
          <div><p class="mb-1.5 text-caption font-medium">{{ t('discounts.takes') }}</p><UiSegmented v-model="form.kind" :label="t('discounts.takes')" :options="(['percent', 'fixed', 'free_shipping'] as const).map((k) => ({ value: k, label: t(`discounts.kind.${k}`), disabled: used || locked }))" /></div>
          <div class="grid grid-cols-2 items-start gap-3">
            <template v-if="form.kind === 'percent'">
              <UiInput v-model="form.percent" :label="t('discounts.kind.percent')" suffix="%" inputmode="numeric" dir="ltr" :error="err('percent')" />
              <UiInput v-model="form.max" :label="t('discounts.max')" :prefix="currencyLabel(currency, locale)" :placeholder="t('discounts.noLimit')" inputmode="decimal" dir="ltr" :error="err('max')" />
            </template>
            <UiInput v-if="form.kind === 'fixed'" v-model="form.amount" :label="t('discounts.kind.fixed')" :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" :error="err('amount')" />
            <UiInput v-model="form.min" :label="t('discounts.min')" :prefix="currencyLabel(currency, locale)" :placeholder="t('discounts.none')" inputmode="decimal" dir="ltr" :error="err('min')" />
            <UiInput v-model="form.uses" :label="t('discounts.uses')" :placeholder="t('discounts.noLimit')" inputmode="numeric" dir="ltr" :error="err('uses')" />
            <UiInput v-model="form.perCustomer" :label="t('discounts.perCustomer')" :placeholder="t('discounts.noLimit')" inputmode="numeric" dir="ltr" :error="err('perCustomer')" />
          </div>
          <div class="grid grid-cols-2 items-start gap-3">
            <UiDateField v-model="form.starts" :label="t('discounts.starts')" :hint="t('discounts.startsHint')" />
            <UiDateField v-model="form.ends" :label="t('discounts.ends')" :hint="t('discounts.endsHint')" :min="form.starts || undefined" :error="err('ends')" />
          </div>
          <UiSwitch v-model="form.active" :label="t('discounts.active')" :description="t('discounts.activeHint')" :disabled="locked" />
        </fieldset>
      </form>
    </SettingsCard>
    <template v-if="!locked" #footer>
      <UiButton size="sm" type="submit" form="discount-form" :disabled="(!!discount && !dirty) || !currencyKnown" :loading="busy === 'save'">{{ t('discounts.save') }}</UiButton>
      <UiButton size="sm" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="discount" class="ms-auto" size="sm" variant="danger-quiet" @click="emit('remove', discount)">{{ t(used ? 'discounts.archive' : 'settingsUi.delete') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
