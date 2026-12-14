<script setup lang="ts">
import type { TableColumn } from '../../../../ui/components/UiTable.vue'
import { billingErrorKey, contactBody, contactForm, invoiceTone, mayOrganisationBilling, money, statusTone, type BillingContact, type Invoice, type OrgWorkspace } from '../../../utils/billing'

/**
 * Billing across the organisation (#371), for its owners and its billing role: every workspace's plan, usage and
 * what it owes, the invoices of all of them, and the billing contact printed on invoices. Plans stay per workspace
 * (ADR 0012): to change one, open that workspace's billing page.
 */
type OrgInvoice = Invoice & { workspace: { id: string; name: string | null } }

const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
useHead({ title: () => `${t('billing.org.title')} · ${t('brand.name')}` })

const mine = computed(() => session.organizations.find((o) => o.id && o.id === session.workspace?.organization_id) ?? null)
const allowed = computed(() => mayOrganisationBilling(mine.value?.role))
const header = computed(() => ({ header: { 'X-Organization-Id': mine.value?.id ?? '' } }))

const workspaces = ref<OrgWorkspace[]>([])
const contact = ref<BillingContact | null>(null)
const state = ref<'loading' | 'ok' | 'failed'>('loading')
const problem = ref<ApiError | null>(null)
const form = reactive(contactForm(null))
async function load() {
  if (!mine.value?.id || !allowed.value) return
  state.value = 'loading'
  try {
    const res = (await call(useApi().GET('/organization/billing', { params: header.value }))).data
    workspaces.value = res.workspaces
    contact.value = res.contact ?? null
    Object.assign(form, contactForm(contact.value))
    state.value = 'ok'
  } catch (e) {
    problem.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
    state.value = 'failed'
  }
}

const invoices = ref<OrgInvoice[]>([])
const before = ref<string | null>(null)
const invoicesState = ref<'loading' | 'ok' | 'failed'>('loading')
const more = ref(false)
async function loadInvoices(next?: string) {
  if (!mine.value?.id || !allowed.value) return
  if (next) more.value = true
  else invoicesState.value = 'loading'
  try {
    const res = await call(useApi().GET('/organization/billing/invoices', { params: { ...header.value, query: { per_page: 20, ...(next ? { before: next } : {}) } } }))
    invoices.value = next ? [...invoices.value, ...res.data] : res.data
    before.value = res.meta?.next_before ?? null
    invoicesState.value = 'ok'
  } catch {
    if (next) toast.error(t('billing.invoices.failed'))
    else invoicesState.value = 'failed'
  } finally {
    more.value = false
  }
}
watch(() => [mine.value?.id, allowed.value], () => { void load(); void loadInvoices() }, { immediate: true })

const workspaceColumns = computed<TableColumn[]>(() => [
  { id: 'workspace', label: t('billing.org.workspace'), primary: true },
  { id: 'status', label: t('billing.invoices.status') },
  { id: 'plan', label: t('billing.plan.title') },
  { id: 'usage', label: t('billing.usage.title'), numeric: true },
  { id: 'amount_due', label: t('billing.invoice.amountDue'), numeric: true },
])
const invoiceColumns = computed<TableColumn[]>(() => [
  { id: 'number', label: t('billing.invoices.number'), primary: true },
  { id: 'workspace', label: t('billing.org.workspace') },
  { id: 'issued_at', label: t('billing.invoice.issued'), class: 'text-muted' },
  { id: 'status', label: t('billing.invoices.status') },
  { id: 'amount_due', label: t('billing.invoice.amountDue'), numeric: true },
  { id: 'open', label: t('billing.invoice.view'), hideLabel: true, align: 'end' },
])
const shown = ref<OrgInvoice | null>(null)
const open = computed({ get: () => shown.value !== null, set: (v) => { if (!v) shown.value = null } })
const n = (v: number) => formatNumber(v, locale.value)

// the billing contact
const saving = ref(false)
const emailError = ref<string | undefined>()
async function save() {
  emailError.value = !form.email.trim() ? t('forms.required') : !/^\S+@\S+\.\S+$/.test(form.email.trim()) ? t('billing.errors.email') : undefined
  if (emailError.value || saving.value) return
  saving.value = true
  try {
    contact.value = (await call(useApi().PUT('/organization/billing/contact', { params: header.value, body: contactBody(form) }))).data
    Object.assign(form, contactForm(contact.value))
    toast.success(t('billing.contact.saved'))
  } catch (e) {
    if (e instanceof ApiError && e.field('email')) emailError.value = t('billing.errors.email')
    else toast.error(t(e instanceof ApiError ? billingErrorKey(e.problem) : 'errors.generic'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsFrame>
    <NuxtLink to="/settings/organisation" class="mb-2 inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-indigo hover:underline">
      <UiIcon name="arrowStart" :size="16" />{{ t('settingsNav.organisation') }}
    </NuxtLink>
    <header>
      <h2 class="text-2xl font-bold">{{ t('billing.org.title') }}</h2>
      <p class="mt-1 text-body text-muted">{{ t('billing.org.sub', { name: mine?.name ?? '' }) }}</p>
    </header>

    <UiEmptyState v-if="!allowed" class="mt-6" icon="eyeOff" :title="t('billing.org.denied.title')" :body="t('billing.org.denied.body')" />
    <div v-else class="mt-6 flex flex-col gap-4">
      <UiCard :title="t('billing.org.workspaces')" flush>
        <div class="max-md:p-4">
          <UiTable :caption="t('billing.org.workspaces')" :columns="workspaceColumns" :rows="workspaces" :row-key="(w) => w.workspace.id" stack :stack-below="560" class="md:rounded-none md:border-0" :loading="state === 'loading'" :error="state === 'failed'" :skeleton-rows="2">
            <template #cell-workspace="{ row }"><bdi>{{ row.workspace.name }}</bdi></template>
            <template #cell-status="{ row }">
              <UiBadge v-if="row.status" :tone="statusTone(row.status)">{{ t(`billing.statusName.${row.status}`) }}</UiBadge>
              <span v-else class="text-muted">{{ t('billing.org.notStarted') }}</span>
              <UiBadge v-if="row.access === 'limited'" tone="warning" class="ms-1">{{ t('billing.org.limited') }}</UiBadge>
            </template>
            <template #cell-plan="{ row }"><template v-if="row.plan"><bdi>{{ row.plan }}</bdi><span v-if="row.interval" class="text-muted"> · {{ t(`billing.interval.${row.interval === 'year' ? 'year' : 'month'}`) }}</span></template><span v-else class="text-muted">—</span></template>
            <template #cell-usage="{ row }"><bdi v-if="row.usage">{{ n(row.usage.used) }} / {{ n(row.usage.included) }}</bdi><span v-else class="text-muted">—</span></template>
            <template #cell-amount_due="{ row }"><bdi :class="row.amount_due > 0 ? 'font-semibold' : 'text-muted'">{{ money(row.amount_due, locale, row.currency) }}</bdi></template>
            <template #empty><UiEmptyState compact icon="building" :title="t('billing.org.noWorkspaces')" /></template>
            <template #error><UiErrorState compact :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" @retry="load" /></template>
          </UiTable>
        </div>
        <template #footer><p class="text-caption text-muted">{{ t('billing.org.perWorkspace') }}</p></template>
      </UiCard>

      <UiCard :title="t('billing.org.invoices')" flush>
        <div class="max-md:p-4">
          <UiTable
            :caption="t('billing.org.invoices')" :columns="invoiceColumns" :rows="invoices" stack :stack-below="640" class="md:rounded-none md:border-0"
            :loading="invoicesState === 'loading'" :error="invoicesState === 'failed'" :skeleton-rows="3"
            :loaded="invoices.length" :has-more="!!before" :loading-more="more" @load-more="before && loadInvoices(before)"
          >
            <template #cell-number="{ row }"><bdi dir="ltr">{{ row.number }}</bdi></template>
            <template #cell-workspace="{ row }"><bdi>{{ row.workspace.name ?? '—' }}</bdi></template>
            <template #cell-issued_at="{ row }">{{ formatDate(row.issued_at, locale) }}</template>
            <template #cell-status="{ row }"><UiBadge :tone="invoiceTone(row.status)">{{ t(`billing.invoice.status.${row.status}`) }}</UiBadge></template>
            <template #cell-amount_due="{ row }"><bdi>{{ money(row.amount_due, locale, row.currency) }}</bdi></template>
            <template #cell-open="{ row }"><UiButton size="sm" variant="ghost" :aria-label="`${t('billing.invoice.view')} · ${row.number}`" @click="shown = row">{{ t('billing.invoice.view') }}</UiButton></template>
            <template #empty><UiEmptyState compact icon="orders" :title="t('billing.invoices.empty.title')" :body="t('billing.invoices.empty.body')" /></template>
            <template #error><UiErrorState compact :message="t('billing.invoices.failed')" @retry="loadInvoices()" /></template>
          </UiTable>
        </div>
      </UiCard>

      <UiCard :title="t('billing.contact.title')" :description="t('billing.contact.sub')">
        <form class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
          <UiInput v-model="form.email" type="email" dir="ltr" autocomplete="email" :label="t('billing.contact.email')" :hint="t('billing.contact.emailHint')" :error="emailError" />
          <UiInput v-model="form.company_name" :label="t('billing.contact.company')" autocomplete="organization" />
          <UiInput v-model="form.tax_id" dir="ltr" :label="t('billing.contact.taxId')" :hint="t('billing.contact.taxIdHint')" />
          <UiInput v-model="form.address" :label="t('billing.contact.address')" autocomplete="street-address" />
          <div class="sm:col-span-2"><UiButton type="submit" :loading="saving" :disabled="state !== 'ok'">{{ t('billing.contact.save') }}</UiButton></div>
        </form>
      </UiCard>
    </div>

    <UiModal v-model="open" :title="shown ? t('billing.invoice.title', { number: shown.number }) : ''" size="lg">
      <BillingInvoiceDetail v-if="shown" :invoice="shown" :workspace-name="shown.workspace.name" :print-to="`/settings/billing/invoice-print?invoice=${shown.id}&org=${mine?.id ?? ''}`" />
    </UiModal>
  </SettingsFrame>
</template>
