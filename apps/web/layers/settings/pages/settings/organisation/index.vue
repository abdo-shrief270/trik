<script setup lang="ts">
/**
 * The organisation above the workspaces (#369): its name (owners and admins of the organisation rename it), your
 * role in it and its workspaces, and the way to its billing (#371) for owners and the billing role. People come later.
 */
const { t, te } = useI18n()
const session = useSessionStore()
const toast = useToast()
useHead({ title: () => `${t('organisation.title')} · ${t('brand.name')}` })

// The organisation of the workspace on screen; an agent added to someone else's store is not in its people list.
const mine = computed(() => session.organizations.find((o) => o.id && o.id === session.workspace?.organization_id) ?? null)

const { data: org, status, error, refresh } = useAsyncData(
  () => `organisation:${mine.value?.id ?? 'none'}`,
  async () => {
    if (!mine.value?.id) return null
    return (await call(useApi().GET('/organization', { params: { header: { 'X-Organization-Id': mine.value.id } } }))).data
  },
  { watch: [() => mine.value?.id] },
)
const problem = computed(() => (error.value instanceof ApiError ? error.value : error.value ? new ApiError(toProblem(0, null)) : null))
const mayRename = computed(() => (org.value?.permissions ?? []).includes('organization.settings.update'))
const roleName = computed(() => { const r = org.value?.role ?? mine.value?.role; return r && te(`organisation.roles.${r}`) ? t(`organisation.roles.${r}`) : '—' })
const workspaces = computed(() => mine.value?.workspaces ?? [])
// its billing page: owners and the billing role (`organization.billing.manage`)
const mayBilling = computed(() => (org.value?.permissions ?? []).includes('organization.billing.manage') || mayOrganisationBilling(org.value?.role ?? mine.value?.role))

const name = ref('')
const nameError = ref<string | undefined>()
watch(org, (o) => { name.value = o?.name ?? mine.value?.name ?? '' }, { immediate: true })
const changed = computed(() => name.value.trim() !== (org.value?.name ?? ''))
const saving = ref(false)
async function save() {
  const value = name.value.trim()
  nameError.value = !value ? t('forms.required') : value.length > 120 ? t('organisation.nameTooLong') : undefined
  if (nameError.value || !mine.value?.id || !changed.value) return
  saving.value = true
  try {
    await call(useApi().PATCH('/organization', { params: { header: { 'X-Organization-Id': mine.value.id } }, body: { name: value } }))
    toast.success(t('organisation.saved'))
    // The switcher lists workspaces under this name: read it again.
    await Promise.all([refresh(), session.load().catch(() => {})])
  } catch (e) {
    if (e instanceof ApiError && e.field('name')) nameError.value = t('organisation.nameInvalid')
    else toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsFrame>
    <UiCard v-if="!mine">
      <UiEmptyState icon="building" :title="t('organisation.notYours.title')" :body="t('organisation.notYours.body')" />
    </UiCard>
    <UiCard v-else-if="problem">
      <UiEmptyState v-if="problem.status === 403" icon="eyeOff" :title="t('organisation.noAccess.title')" :body="t('organisation.noAccess.body')" />
      <UiErrorState v-else :message="t(problemMessageKey(problem.problem))" :request-id="problem.problem.requestId" support-to="/support" @retry="refresh()" />
    </UiCard>
    <template v-else>
      <UiCard :title="t('organisation.title')" :description="t('organisation.sub')">
        <div v-if="status === 'pending' && !org" class="space-y-4"><UiSkeleton v-for="n in 2" :key="n" class="h-11" /></div>
        <form v-else class="space-y-5" novalidate @submit.prevent="save">
          <div class="max-w-md">
            <UiInput v-model="name" :label="t('organisation.name')" autocomplete="organization" :disabled="!mayRename" :error="nameError" :hint="mayRename ? t('organisation.nameHint') : t('organisation.readOnly')" />
          </div>
          <dl>
            <dt class="text-sm font-semibold">{{ t('organisation.yourRole') }}</dt>
            <dd class="mt-1"><UiBadge>{{ roleName }}</UiBadge></dd>
          </dl>
          <div v-if="mayRename" class="flex justify-end">
            <UiButton type="submit" :loading="saving" :disabled="!changed">{{ t('organisation.save') }}</UiButton>
          </div>
        </form>
      </UiCard>

      <UiCard class="mt-6" :title="t('organisation.workspaces')" :description="t('organisation.workspacesSub')" flush>
        <ul class="divide-y divide-line border-t border-line">
          <li v-for="w in workspaces" :key="w.id" class="flex items-center gap-3 px-6 py-3">
            <UiAvatar :id="w.id" :name="w.name ?? '?'" size="sm" square />
            <span class="min-w-0 flex-1">
              <span class="block truncate font-semibold"><bdi>{{ w.name }}</bdi></span>
              <span class="block text-caption text-muted">{{ te(`roles.${w.role}`) ? t(`roles.${w.role}`) : w.role }}</span>
            </span>
            <UiBadge v-if="w.id === session.workspaceId" tone="indigo">{{ t('organisation.current') }}</UiBadge>
          </li>
        </ul>
      </UiCard>

      <UiCard v-if="mayBilling" class="mt-6" :title="t('billing.org.title')" :description="t('billing.org.linkSub', { name: org?.name ?? mine.name ?? '' })">
        <UiButton variant="secondary" to="/settings/organisation/billing">{{ t('billing.org.open') }}<UiIcon name="chevronRight" :size="16" /></UiButton>
      </UiCard>
    </template>
  </SettingsFrame>
</template>
