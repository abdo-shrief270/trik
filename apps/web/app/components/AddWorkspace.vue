<script setup lang="ts">
/** "Add a workspace" (W65): another brand or shop, in an organisation this person runs, or in a new one of their own. Trik moves to it once it is made. */
const open = defineModel<boolean>({ required: true })
const { t } = useI18n()
const formId = useId() // more than one of these can be in the document: the button must send its own form
const session = useSessionStore()
const mayLeave = useWorkspaceLeave()
const toast = useToast()
const name = ref('')
const organization = ref('')
const error = ref('')
const problem = ref('')
const saving = ref(false)
// the API needs one named when the person runs several
const mine = computed(() => session.organizations.filter((o) => o.role === 'owner' || o.role === 'admin'))
watch(open, (v) => {
  if (!v) return
  name.value = error.value = problem.value = ''
  organization.value = mine.value.find((o) => o.id === session.workspace?.organization_id)?.id ?? mine.value[0]?.id ?? ''
})
let once: { 'Idempotency-Key': string } = { 'Idempotency-Key': crypto.randomUUID() }
watch([open, name, organization], () => { once = { 'Idempotency-Key': crypto.randomUUID() } })
async function save() {
  error.value = name.value.trim() ? '' : t('forms.required')
  problem.value = ''
  if (error.value || saving.value) return
  saving.value = true
  try {
    const res = await call(useApi().POST('/workspaces', { headers: once, body: { name: name.value.trim(), ...(organization.value ? { organization_id: organization.value } : {}) } }))
    await session.load()
    open.value = false
    toast.success(t('shell.workspaceAdded', { name: name.value.trim() }))
    if (!res.data?.id || !(await mayLeave())) return // it is in the switcher's list; unsaved changes stay on this page
    session.selectWorkspace(res.data.id)
    await nextTick() // the drafts let go before the page is left
    await navigateTo('/')
    void refreshNuxtData()
  } catch (e) {
    problem.value = e instanceof ApiError && e.code === 'workspace-limit' ? t('shell.workspaceLimit') : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('shell.addWorkspace')">
    <form :id="formId" class="flex flex-col gap-3" novalidate @submit.prevent="save">
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
      <p class="text-muted">{{ t('shell.addWorkspaceHint') }}</p>
      <UiInput v-model="name" :label="t('shell.workspaceName')" maxlength="120" dir="auto" required :error="error || undefined" />
      <UiSelect v-if="mine.length > 1" v-model="organization" :label="t('settingsNav.organisation')" :options="mine.map((o) => ({ value: o.id ?? '', label: o.name ?? '' }))" />
    </form>
    <template #footer><UiButton variant="secondary" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" :form="formId" :loading="saving">{{ t('shell.addWorkspace') }}</UiButton></template>
  </UiModal>
</template>
