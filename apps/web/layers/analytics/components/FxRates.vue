<script setup lang="ts">
import type { components } from '~/types/api'
import { CURRENCIES } from '../../settings/utils/workspace'

/**
 * Exchange rates into the shop's currency (W27, #220): the ones stored, and the days whose ad spend waits for one. A rate
 * holds from its day on, until the next one.
 */
type Rate = components['schemas']['FxRate']
const props = defineProps<{ rates: Rate[]; currency: string; missing: { currency: string; day: string }[] }>()
const emit = defineEmits<{ changed: [] }>()
const { t, day, locale } = useReportText()
const { can } = usePermissions()
const { timeZone } = useWorkspaceSettings()
const toast = useToast()
const confirm = useConfirm()
const manage = computed(() => can('profit.costs.manage'))
const { shown, left, more } = useMore(() => props.rates, 4)
const gap = computed(() => props.missing.at(-1) ?? null) // the earliest: one rate from there covers the days after it

const open = ref(false)
const saving = ref(false)
const form = reactive({ currency: 'USD', day: '', rate: '' })
const error = ref('')
const options = computed(() => [...new Set([form.currency, ...CURRENCIES])].filter((c) => c !== props.currency).map((c) => ({ value: c as string, label: c as string })))
function start(m?: { currency: string; day: string } | null) {
  Object.assign(form, { currency: m?.currency ?? (props.currency === 'USD' ? 'EUR' : 'USD'), day: m?.day ?? todayIn(timeZone.value), rate: '' })
  error.value = ''
  open.value = true
}
async function save() {
  const rate = toWesternDigits(form.rate).trim().replace('٫', '.').replace(',', '.')
  if (!/^\d{1,9}(\.\d{1,6})?$/.test(rate) || !(Number(rate) > 0)) return void (error.value = t('reports.fx.wrong'))
  saving.value = true
  error.value = ''
  try {
    await call(useApi().PUT('/profit/fx-rates', { params: inWorkspace(), body: { currency: form.currency, effective_from: form.day, rate } }))
    open.value = false
    toast.success(t('reports.fx.saved'))
    emit('changed')
  } catch (e) {
    error.value = e instanceof ApiError ? t(e.problem.errors?.rate ? 'reports.fx.wrong' : problemMessageKey(e.problem)) : t('errors.generic')
  } finally {
    saving.value = false
  }
}
async function remove(r: Rate) {
  if (!(await confirm({ title: t('reports.fx.removeTitle', { currency: r.currency, day: day(r.effective_from, 'medium') }), body: t('reports.fx.removeBody'), confirmLabel: t('reports.fx.remove'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/profit/fx-rates/{currency}/{day}', { params: { ...inWorkspace(), path: { currency: r.currency, day: r.effective_from } } }))
    emit('changed')
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  }
}
const formId = useId() // more than one of these can be in the document
</script>

<template>
  <section class="rounded-card border border-line bg-surface px-3.5 py-3 max-md:px-4" :aria-label="t('reports.fx.title')">
    <h2 class="text-title font-semibold">{{ t('reports.fx.title') }}</h2>
    <ul class="mt-1 divide-y divide-line-soft">
      <li v-for="r in shown" :key="`${r.currency}${r.effective_from}`" class="flex items-center justify-between gap-2 py-1.5">
        <span class="text-muted">{{ t('reports.fx.from', { currency: r.currency, day: day(r.effective_from) }) }}</span>
        <span class="flex shrink-0 items-center gap-1"><bdi class="font-semibold tabular-nums">{{ locale === 'ar' ? `${r.rate} ${currencyLabel(currency, locale)}` : `${currency} ${r.rate}` }}</bdi><UiButton v-if="manage" icon="x" size="sm" variant="ghost" :label="t('reports.fx.removeOne', { currency: r.currency, day: day(r.effective_from) })" @click="remove(r)" /></span>
      </li>
      <li v-for="m in missing.slice(0, 3)" :key="`m${m.currency}${m.day}`" class="flex items-center justify-between gap-2 py-1.5"><span class="text-muted">{{ m.currency }} · {{ day(m.day) }}</span><span class="font-semibold text-warning">{{ t('reports.fx.missing') }}</span></li>
    </ul>
    <ReportMore :left="left" @more="more" />
    <p v-if="!rates.length && !missing.length" class="mt-1 text-muted">{{ t('reports.fx.none') }}</p>
    <p class="mt-2 text-caption text-muted">{{ t('reports.fx.note') }}</p>
    <UiButton v-if="manage" class="mt-2.5 max-md:h-10 max-md:w-full" size="sm" variant="secondary" @click="start(gap)"><UiIcon name="plus" :size="14" />{{ gap ? t('reports.fx.addFor', { day: day(gap.day) }) : t('reports.fx.add') }}</UiButton>

    <UiModal v-model="open" size="sm" :title="t('reports.fx.add')" :dismissible="!saving">
      <form :id="formId" class="space-y-3.5" novalidate @submit.prevent="save">
        <UiSelect v-model="form.currency" :label="t('reports.ads.form.currency')" :options="options" />
        <UiDateField v-model="form.day" :label="t('reports.fx.day')" :max="todayIn(timeZone)" required />
        <UiInput v-model="form.rate" inputmode="decimal" dir="ltr" :label="t('reports.fx.rate', { currency: form.currency })" :suffix="currencyLabel(currency, locale)" :error="error || undefined" autocomplete="off" />
      </form>
      <template #footer><UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" :form="formId" :loading="saving">{{ t('results.save') }}</UiButton></template>
    </UiModal>
  </section>
</template>
