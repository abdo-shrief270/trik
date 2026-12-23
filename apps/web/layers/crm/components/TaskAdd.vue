<script setup lang="ts">
import type { components } from '~/types/api'
import { idempotencyKeeper } from '../../inbox/utils/templates'
import type { Deal } from '../utils/deals'
import { fromWall, tomorrowAtTen, type Task } from '../utils/tasks'

/** "Add a follow-up task": type it and press Enter (due tomorrow at ten, yours), or set the customer, time and owner. */
const props = defineProps<{ mayAssign: boolean; deal: Deal | null; contact: components['schemas']['CrmCustomer'] | null }>()
const emit = defineEmits<{ added: [Task]; unlink: [] }>()
const { t } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { timeZone } = useWorkspaceSettings()
const explain = useCrmError()
const keys = idempotencyKeeper()
const title = ref('')
const due = ref('')
const owner = ref('')
const customer = ref<components['schemas']['CrmCustomer'] | null>(null)
const more = ref(false)
const saving = ref(false)
const failure = ref('')
const input = ref<HTMLInputElement | null>(null)
let suggested = ''
function reset() {
  title.value = ''
  due.value = suggested = tomorrowAtTen(new Date(), timeZone.value)
  owner.value = session.user?.id ?? ''
  customer.value = props.deal?.contact ?? props.contact
}
watch([() => session.user?.id, () => session.workspaceId], reset, { immediate: true })
/** "Tomorrow at ten" is worked out again when the workspace's clock arrives, and on a page left open overnight, until someone sets a time. */
function freshDue() {
  if (due.value !== suggested) return
  due.value = suggested = tomorrowAtTen(new Date(), timeZone.value)
}
watch(timeZone, freshDue)
watch(() => [props.deal?.id, props.contact?.id], ([d, c]) => {
  customer.value = props.deal?.contact ?? props.contact
  if (d || c) { more.value = true; void nextTick(() => input.value?.focus()) }
}, { immediate: true })
const problem = computed(() => (!fromWall(due.value, timeZone.value) ? t('crm.tasks.dueRequired') : [...title.value.trim()].length > 200 ? t('forms.tooLong') : ''))
async function save() {
  const text = title.value.trim()
  if (!text || saving.value) return void input.value?.focus()
  if (problem.value) return void (failure.value = problem.value)
  const body = { title: text, due_at: fromWall(due.value, timeZone.value)!, ...(owner.value ? { owner_id: owner.value } : {}), ...(props.deal ? { deal_id: props.deal.id } : customer.value ? { contact_id: customer.value.id } : {}) }
  saving.value = true
  failure.value = ''
  try {
    const made = (await call(useApi().POST('/crm/tasks', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor(body) } }, body }))).data
    keys.reset()
    reset()
    toast.success(t('crm.tasks.added'))
    emit('added', made)
  } catch (e) {
    failure.value = explain(e)
  } finally {
    saving.value = false
    void nextTick(() => input.value?.focus())
  }
}
defineExpose({ focus: () => { more.value = true; input.value?.focus() } })
</script>

<template>
  <form class="rounded-card border border-line px-3 py-2" @submit.prevent="save" @focusin="more = true; freshDue()">
    <div class="flex items-center gap-2.5">
      <UiIcon name="plus" :size="16" class="shrink-0 text-muted" />
      <input ref="input" v-model="title" type="text" dir="auto" maxlength="200" autocomplete="off" :aria-label="t('crm.tasks.add')" :placeholder="t('crm.tasks.add')" class="h-9 min-w-0 flex-1 bg-transparent outline-none placeholder:text-muted max-md:text-base">
      <UiButton type="submit" size="sm" variant="secondary" :loading="saving" :disabled="!title.trim()">{{ t('crm.tasks.addShort') }}</UiButton>
    </div>
    <div v-if="more" class="mt-2 grid items-end gap-2 border-t border-line-soft pt-2.5 pb-1 md:grid-cols-3">
      <div v-if="deal" class="space-y-1"><p class="font-medium">{{ t('crm.tasks.deal') }}</p><p class="flex min-h-9 items-center gap-2 rounded-control border border-line ps-2.5 pe-1"><span class="min-w-0 flex-1 truncate"><bdi>{{ deal.title }}</bdi></span><UiButton icon="x" size="sm" variant="ghost" :label="t('crm.tasks.unlink')" @click="emit('unlink')" /></p></div>
      <CustomerPick v-else-if="can('contacts.contacts.view')" v-model="customer" :label="t('crm.deals.customer')" />
      <WallClockField v-model="due" :label="t('crm.tasks.due')" />
      <OwnerSelect v-model="owner" :label="t('crm.owner.label')" :disabled="!mayAssign" />
    </div>
    <p v-if="failure" class="mt-1 text-caption text-danger" role="alert">{{ failure }}</p>
  </form>
</template>
