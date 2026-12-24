<script setup lang="ts">
import { billingErrorKey, contactBody, contactForm, mayOrganisationBilling, type BillingContact, type OrgWorkspace } from '../../../../billing/utils/billing'

/**
 * S6, the organisation above the workspaces (#369): its name and your role, its brands compared (#372), its people
 * (#367), transfers (#373), the invoices of every brand and the billing contact (#371). Each part shows only to
 * someone whose organisation role allows it.
 */
const { t, te } = useI18n()
const session = useSessionStore()
const { busy, run } = useSettingsAction()
const { mine, org, status, error, refresh, params, may } = useOrganisation()
useHead({ title: () => `${t('organisation.title')} · ${t('brand.name')}` })

const problem = computed(() => (error.value instanceof ApiError ? error.value : error.value ? new ApiError(toProblem(0, null)) : null))
const mayRename = computed(() => may('organization.settings.update'))
const mayBilling = computed(() => may('organization.billing.manage') || (!org.value && mayOrganisationBilling(mine.value?.role)))
const roleName = computed(() => { const r = org.value?.role ?? mine.value?.role; return r && te(`organisation.roles.${r}`) ? t(`organisation.roles.${r}`) : '—' })

const { data: billing, error: billingError, refresh: refreshBilling } = useAsyncData(() => `org-billing:${mine.value?.id}:${mayBilling.value}`, async (): Promise<{ workspaces: OrgWorkspace[]; contact: BillingContact | null } | null> => {
  if (!mine.value?.id || !mayBilling.value) return null
  const res = (await call(useApi().GET('/organization/billing', { params: params() }))).data
  return { workspaces: res.workspaces, contact: res.contact ?? null }
})

// ---- one save bar: the name and the billing contact
const name = useSettingsDraft(() => (org.value ? { name: org.value.name ?? '' } : null))
const contact = useSettingsDraft(() => (billing.value ? { ...contactForm(billing.value.contact) } : null))
const errors = reactive<{ name?: string; email?: string }>({})
const dirty = computed(() => name.changes.value + contact.changes.value)
function discard() { name.reset(); contact.reset(); errors.name = errors.email = undefined }
async function save() {
  const value = name.draft.value?.name.trim() ?? ''
  const c = contact.draft.value
  errors.name = !name.dirty.value ? undefined : !value ? t('forms.required') : value.length > 120 ? t('organisation.nameTooLong') : undefined
  errors.email = !contact.dirty.value || !c ? undefined : checkEmail(c.email) ? t(`forms.${checkEmail(c.email)}`) : undefined
  if (!errors.name && !errors.email) {
    await run('save', async () => {
      if (name.dirty.value) {
        await call(useApi().PATCH('/organization', { params: params(), body: { name: value } }))
        name.commit({ name: value })
        // the switcher lists workspaces under this name: read it again
        await Promise.all([refresh(), session.load().catch(() => {})])
      }
      if (contact.dirty.value && c) {
        const saved = (await call(useApi().PUT('/organization/billing/contact', { params: params(), body: contactBody(c) }))).data
        contact.commit({ ...contactForm(saved) })
        if (billing.value) billing.value = { ...billing.value, contact: saved }
      }
    }, t('settingsUi.saved'), (e) => {
      if (!(e instanceof ApiError)) return undefined
      errors.name = e.field('name') ? t('organisation.nameInvalid') : undefined
      errors.email = e.field('email') ? t('billing.errors.email') : undefined
      return errors.name || errors.email ? true : t(billingErrorKey(e.problem))
    })
  }
  if (errors.name || errors.email) { await nextTick(); focusFirstInvalid() }
}

const counts = reactive<{ people?: number; transfers?: number }>({})
const mayPeople = computed(() => may('organization.members.view'))
const mayTransfer = computed(() => may('organization.workspaces.transfer'))
const sections = computed(() => [
  { id: 'brands', label: t('settingsUi.org.brands'), count: mine.value?.workspaces?.length },
  ...(mayPeople.value ? [{ id: 'people', label: t('settingsUi.org.people'), count: counts.people }] : []),
  ...(mayTransfer.value ? [{ id: 'transfers', label: t('settingsUi.org.transfers'), count: counts.transfers || null }] : []),
  ...(mayBilling.value ? [{ id: 'invoices', label: t('settingsUi.org.invoicesTab') }, { id: 'contact', label: t('billing.contact.title') }] : []),
])
</script>

<template>
  <SettingsFrame :subtitle="t('organisation.sub')" wide :dirty="org && (mayRename || mayBilling) ? dirty : undefined" :saving="busy === 'save'" @save="save" @discard="discard">
    <template v-if="org" #tabs><SettingsJump :label="t('organisation.title')" :sections="sections" /></template>
    <UiEmptyState v-if="!mine" icon="building" :title="t('organisation.notYours.title')" :body="t('organisation.notYours.body')" />
    <UiProblemState v-else-if="problem?.status === 403" kind="permission" :title="t('organisation.noAccess.title')" :body="t('organisation.noAccess.body')" />
    <UiErrorState v-else-if="problem" :message="t(problemMessageKey(problem.problem))" :request-id="problem.problem.requestId" support-to="/support" @retry="refresh()" />
    <UiSkeletonRows v-else-if="status === 'pending' && !org" shape="cards" :rows="3" />
    <template v-else-if="org && name.draft.value">
      <SettingsCard class="w-full max-w-3xl" :title="t('organisation.title')">
        <SettingsRow :label="t('organisation.name')" :hint="mayRename ? t('organisation.nameHint') : t('organisation.readOnly')">
          <UiInput v-model="name.draft.value.name" :label="t('organisation.name')" hide-label autocomplete="organization" :disabled="!mayRename" :error="errors.name" />
        </SettingsRow>
        <SettingsRow :label="t('organisation.yourRole')" inline><UiChip>{{ roleName }}</UiChip></SettingsRow>
      </SettingsCard>
      <UiAlert v-if="billingError" tone="danger">{{ t('settingsUi.org.billingFailed') }}<template #action><UiButton size="sm" variant="secondary" @click="refreshBilling()">{{ t('ui.error.retry') }}</UiButton></template></UiAlert>
      <OrgBrands :billing="billing?.workspaces ?? null" :may-report="may('organization.reports.view')" />
      <OrgPeople v-if="mayPeople" :may-manage="may('organization.members.manage')" :may-place="may('organization.workspace_members.manage')" @count="counts.people = $event" />
      <OrgTransfers v-if="mayTransfer" @count="counts.transfers = $event" @moved="refreshBilling()" />
      <OrgInvoices v-if="mayBilling && org.id" :org="org.id" />
      <SettingsCard v-if="contact.draft.value" id="contact" class="w-full max-w-3xl" :title="t('billing.contact.title')" :description="t('billing.contact.sub')">
        <SettingsRow :label="t('billing.contact.email')" :hint="t('billing.contact.emailHint')"><UiInput v-model="contact.draft.value.email" type="email" dir="ltr" autocomplete="email" :label="t('billing.contact.email')" hide-label :error="errors.email" /></SettingsRow>
        <SettingsRow :label="t('billing.contact.company')"><UiInput v-model="contact.draft.value.company_name" autocomplete="organization" :label="t('billing.contact.company')" hide-label :maxlength="160" /></SettingsRow>
        <SettingsRow :label="t('billing.contact.taxId')" :hint="t('billing.contact.taxIdHint')"><UiInput v-model="contact.draft.value.tax_id" dir="ltr" :label="t('billing.contact.taxId')" hide-label :maxlength="40" /></SettingsRow>
        <SettingsRow :label="t('billing.contact.address')"><UiInput v-model="contact.draft.value.address" autocomplete="street-address" :label="t('billing.contact.address')" hide-label :maxlength="500" /></SettingsRow>
      </SettingsCard>
    </template>
  </SettingsFrame>
</template>
