<script setup lang="ts">
import type { components } from '~/types/api'
import { minorUnitsToInput, parseMinorUnits } from '../../ui/utils/money'
import { bpToPercent, percentToBp } from '../utils/team'

/** One agent's monthly target and commission (W29, #281): each target is optional; commission is an amount per delivered order, a share of delivered value, or both. */
type Target = components['schemas']['AgentTarget']
const props = defineProps<{ people: { id: string; name: string }[]; rows: Target[]; month: string; monthName: string; pick: string | null; currency: string }>()
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ saved: [] }>()
const { t, locale } = useReportText()
const toast = useToast()
const { currencyKnown } = useWorkspaceSettings()
/** The targets carry their currency; without one yet, the amounts wait for the shop's. */
const mayPrice = computed(() => currencyKnown.value || props.rows.some((r) => !!r.currency))
const user = ref('')
const form = reactive({ confirmed: '', delivered: '', value: '', per: '', rate: '' })
const errors = ref<Record<string, string>>({})
const problem = ref('')
const saving = ref(false)
const MAX = 100_000_000_00
function fill() {
  const r = props.rows.find((x) => x.user_id === user.value)
  const n = (v?: number | null) => (v == null ? '' : String(v))
  const m = (v?: number | null) => (v == null ? '' : minorUnitsToInput(v, r?.currency ?? props.currency))
  Object.assign(form, { confirmed: n(r?.targets.confirmed_orders), delivered: n(r?.targets.delivered_orders), value: m(r?.targets.delivered_value), per: r?.commission.per_delivered ? m(r.commission.per_delivered) : '', rate: r?.commission.rate_bp ? bpToPercent(r.commission.rate_bp) : '' })
  errors.value = {}
  problem.value = ''
}
watch(open, (on) => { if (on) { user.value = props.pick ?? props.people[0]?.id ?? ''; fill() } })
watch(user, fill)
// the targets, or the shop's currency, came while it was open: never over what somebody typed meanwhile
watch(mayPrice, (on) => { if (on && open.value && Object.values(form).every((v) => !v)) fill() })
const whole = (s: string) => { const v = toWesternDigits(s).replace(/[,٬\s]/g, ''); return v === '' ? null : /^\d{1,7}$/.test(v) ? Number(v) : undefined }
async function save() {
  const confirmed = whole(form.confirmed)
  const delivered = whole(form.delivered)
  const unit = props.rows.find((x) => x.user_id === user.value)?.currency ?? props.currency
  const value = form.value.trim() ? parseMinorUnits(form.value, MAX, unit) : null
  const per = form.per.trim() ? parseMinorUnits(form.per, MAX, unit) : 0
  const rate = percentToBp(toWesternDigits(form.rate))
  const badMoney = (v: string, parsed: number | null) => v.trim() !== '' && parsed === null
  errors.value = {
    ...(confirmed === undefined ? { confirmed: t('reports.targets.badNumber') } : {}), ...(delivered === undefined ? { delivered: t('reports.targets.badNumber') } : {}),
    ...(badMoney(form.value, value) ? { value: t('reports.targets.badAmount') } : {}), ...(badMoney(form.per, per) ? { per: t('reports.targets.badAmount') } : {}), ...(rate === null ? { rate: t('reports.targets.badRate') } : {}),
  }
  if (Object.keys(errors.value).length || !user.value || !mayPrice.value) return
  saving.value = true
  problem.value = ''
  try {
    await call(useApi().PUT('/team/targets/{user}/{month}', { params: { ...inWorkspace(), path: { user: user.value, month: props.month } }, body: { confirmed_orders: confirmed ?? null, delivered_orders: delivered ?? null, delivered_value: value, commission_per_delivered: per ?? 0, commission_rate_bp: rate ?? 0 } }))
    toast.success(t('reports.targets.saved'))
    open.value = false
    emit('saved')
  } catch (e) {
    problem.value = e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" :title="t('reports.targets.setFor', { month: monthName })" :dismissible="!saving">
    <form id="target" class="space-y-3.5" novalidate @submit.prevent="save">
      <UiSelect v-model="user" :label="t('reports.agents.agent')" :options="people.map((p) => ({ value: p.id, label: p.name }))" />
      <CurrencyNotice v-if="!mayPrice" />
      <div class="grid gap-3.5 sm:grid-cols-2">
        <UiInput v-model="form.confirmed" inputmode="numeric" dir="ltr" :label="t('reports.targets.confirmed')" :error="errors.confirmed" autocomplete="off" />
        <UiInput v-model="form.delivered" inputmode="numeric" dir="ltr" :label="t('reports.targets.delivered')" :error="errors.delivered" autocomplete="off" />
      </div>
      <UiInput v-model="form.value" inputmode="decimal" dir="ltr" :label="t('reports.targets.value')" :suffix="currencyLabel(currency, locale)" :hint="t('reports.targets.optional')" :disabled="!mayPrice" :error="errors.value" autocomplete="off" />
      <fieldset class="grid gap-3.5 sm:grid-cols-2"><legend class="mb-1.5 font-medium">{{ t('reports.targets.commission') }}</legend>
        <UiInput v-model="form.per" inputmode="decimal" dir="ltr" :label="t('reports.targets.perOrder')" :suffix="currencyLabel(currency, locale)" :disabled="!mayPrice" :error="errors.per" autocomplete="off" />
        <UiInput v-model="form.rate" inputmode="decimal" dir="ltr" :label="t('reports.targets.ofValue')" suffix="%" :error="errors.rate" autocomplete="off" />
      </fieldset>
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
    </form>
    <template #footer><UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="target" :disabled="!mayPrice" :loading="saving">{{ t('results.save') }}</UiButton></template>
  </UiModal>
</template>
