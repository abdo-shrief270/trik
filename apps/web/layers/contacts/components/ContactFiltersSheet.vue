<script setup lang="ts">
import { CONSENT_FILTERS, FLAG_FILTERS, TIERS, customerFilterCount, type ConsentFilter, type CustomerFilters, type FlagFilter, type TierFilter } from '../utils/customers'

/**
 * The customers list's filters (#555): the value tier, risk flags, and the latest WhatsApp consent per purpose.
 * Each change applies at once (the list reloads behind the sheet).
 */
const props = defineProps<{ filters: CustomerFilters }>()
const emit = defineEmits<{ change: [Partial<CustomerFilters>]; clear: [] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()

const pick = <K extends keyof CustomerFilters>(key: K) => computed({
  get: () => (props.filters[key] as string | null) ?? 'any',
  set: (v: string | string[] | undefined) => emit('change', { [key]: v === 'any' || typeof v !== 'string' ? null : v } as Partial<CustomerFilters>),
})
const tier = pick('tier')
const flag = pick('flag')
const marketing = pick('marketing')
const utility = pick('utility')
const any = computed(() => ({ id: 'any', label: t('customers.filter.any') }))
const tiers = computed(() => [any.value, ...TIERS.map((x: TierFilter) => ({ id: x, label: t(`customers.tier.${x}`) }))])
const flags = computed(() => [any.value, ...FLAG_FILTERS.map((x: FlagFilter) => ({ id: x, label: t(`customers.filter.flagIs.${x}`) }))])
const consents = computed(() => [any.value, ...CONSENT_FILTERS.map((x: ConsentFilter) => ({ id: x, label: t(`consent.status.${x}`) }))])
</script>

<template>
  <UiSheet v-model="open" :title="t('customers.filter.sheetTitle')">
    <div class="space-y-6">
      <section data-filter="tier">
        <h3 class="text-sm font-semibold">{{ t('customers.filter.tier') }}</h3>
        <p class="mb-2 text-caption text-muted">{{ t('customers.filter.tierHint') }}</p>
        <UiFilterChips v-model="tier" wrap :label="t('customers.filter.tier')" :chips="tiers" />
      </section>
      <section data-filter="flag">
        <h3 class="text-sm font-semibold">{{ t('customers.filter.flag') }}</h3>
        <p class="mb-2 text-caption text-muted">{{ t('customers.filter.flagHint') }}</p>
        <UiFilterChips v-model="flag" wrap :label="t('customers.filter.flag')" :chips="flags" />
      </section>
      <section data-filter="marketing">
        <h3 class="mb-2 text-sm font-semibold">{{ t('consent.purpose.marketing') }}</h3>
        <UiFilterChips v-model="marketing" wrap :label="t('consent.purpose.marketing')" :chips="consents" />
      </section>
      <section data-filter="utility">
        <h3 class="text-sm font-semibold">{{ t('consent.purpose.utility') }}</h3>
        <p class="mb-2 text-caption text-muted">{{ t('customers.filter.consentHint') }}</p>
        <UiFilterChips v-model="utility" wrap :label="t('consent.purpose.utility')" :chips="consents" />
      </section>
    </div>
    <template #footer>
      <UiButton variant="ghost" :disabled="!customerFilterCount(filters)" @click="emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
      <UiButton @click="open = false">{{ t('shell.filters.done') }}</UiButton>
    </template>
  </UiSheet>
</template>
