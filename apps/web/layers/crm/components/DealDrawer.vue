<script setup lang="ts">
import type { components } from '~/types/api'
import { idempotencyKeeper } from '../../inbox/utils/templates'
import { isolate } from '../../inbox/utils/bidi'
import type { Deal, Stage } from '../utils/deals'
import type { Task } from '../utils/tasks'

/**
 * One deal, or a new one (W14): its customer, value, owner and closing day, the stage it is in, and its open
 * follow-ups. Moving goes through the page (a lost deal asks why).
 */
const props = defineProps<{ deal: Deal | null; stages: readonly Stage[]; startIn: string | null; contact: components['schemas']['CrmCustomer'] | null; reason: string | null; mayManage: boolean }>()
const emit = defineEmits<{ saved: [deal: Deal, isNew: boolean]; removed: [deal: Deal]; move: [stage: Stage] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can } = usePermissions()
const { currency, currencyKnown } = useWorkspaceSettings()
const when = useWhen()
const { nameOf } = useInboxPeople()
const explain = useCrmError()
const keys = idempotencyKeeper()
const id = useId()

const customer = ref<components['schemas']['CrmCustomer'] | null>(null)
const form = reactive({ title: '', value: '', owner: '', close: '', stage: '' })
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
const openStages = computed(() => props.stages.filter((s) => s.kind === 'open'))
function fill() {
  const d = props.deal
  customer.value = d?.contact ?? props.contact
  Object.assign(form, { title: d?.title ?? '', value: d ? minorUnitsToInput(d.value, d.currency) : '', owner: d ? d.owner_id ?? '' : session.user?.id ?? '', close: d?.expected_close_on ?? '', stage: d?.stage_id ?? props.startIn ?? openStages.value[0]?.id ?? '' })
  attempted.value = false
  failure.value = ''
}
watch(() => [open.value, props.deal?.id], ([v]) => { if (v) fill() }, { immediate: true })
const amount = computed(() => (form.value.trim() ? parseMinorUnits(form.value, undefined, props.deal?.currency ?? currency.value) : 0))
const errors = computed(() => (attempted.value ? {
  title: !form.title.trim() ? t('forms.required') : [...form.title.trim()].length > 160 ? t('forms.tooLong') : undefined,
  value: amount.value === null ? t('crm.segments.problem.money') : undefined,
  customer: customer.value ? undefined : t('crm.deals.customerRequired'),
} : {}))
async function save() {
  attempted.value = true
  failure.value = ''
  await nextTick()
  if (saving.value) return
  if (Object.values(errors.value).some(Boolean)) return void focusFirstInvalid(document.getElementById(id) ?? document)
  const d = props.deal
  const fields = { title: form.title.trim(), value: amount.value ?? 0, owner_id: form.owner || null, expected_close_on: form.close || null }
  saving.value = true
  try {
    let saved: Deal
    if (d) {
      // only what was changed here: a teammate may have changed the rest since this deal was read
      const patch = Object.fromEntries(Object.entries(fields).filter(([k, v]) => v !== (d[k as keyof typeof fields] ?? null)))
      if (!Object.keys(patch).length) return void (open.value = false)
      saved = (await call(useApi().PATCH('/crm/deals/{deal}', { params: { ...inWorkspace(), path: { deal: d.id } }, body: patch }))).data
    }
    else {
      const body = { ...fields, contact_id: customer.value!.id, stage_id: form.stage || null }
      saved = (await call(useApi().POST('/crm/deals', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor(body) } }, body }))).data
      keys.reset()
    }
    open.value = false
    toast.success(t(d ? 'crm.deals.saved' : 'crm.deals.created'))
    emit('saved', saved, !d)
  } catch (e) {
    failure.value = explain(e)
  } finally {
    saving.value = false
  }
}
async function remove() {
  const d = props.deal
  if (!d || !(await confirm({ title: t('crm.deals.deleteTitle', { deal: isolate(d.title) }), body: t('crm.deals.deleteBody'), confirmLabel: t('crm.deals.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/crm/deals/{deal}', { params: { ...inWorkspace(), path: { deal: d.id } } }))
    if (props.deal?.id === d.id) open.value = false
    toast.success(t('crm.deals.deleted'))
    emit('removed', d)
  } catch (e) {
    toast.error(explain(e))
  }
}
const stage = computed({
  get: () => props.deal?.stage_id ?? form.stage,
  set: (v: string) => {
    if (!props.deal) return void (form.stage = v)
    const to = props.stages.find((s) => s.id === v)
    if (to && to.id !== props.deal.stage_id) emit('move', to)
  },
})

// the ways on, for someone who may open them
const NuxtLink = resolveComponent('NuxtLink')
const mayOpen = computed(() => can('contacts.contacts.view'))
const chat = computed(() => can('inbox.conversations.view') && !!props.deal?.conversation_id)
const order = computed(() => can('orders.orders.view') && !!props.deal?.order_id)

// its open follow-ups
const mayTasks = computed(() => can('contacts.tasks.view'))
const tasks = ref<Task[] | null>(null)
watch(() => [open.value, props.deal?.id, mayTasks.value], async () => {
  tasks.value = null
  const d = props.deal
  if (!open.value || !d || !mayTasks.value) return
  try {
    const res = await call(useApi().GET('/crm/tasks', { params: { ...inWorkspace(), query: { deal_id: d.id, per_page: 10 } } }))
    if (props.deal?.id === d.id) tasks.value = res.data ?? []
  } catch {
    // the deal opens without them
  }
}, { immediate: true })
const name = computed(() => customer.value?.name || (customer.value?.phone ? formatPhone(customer.value?.phone) : '') || t('contacts.noName'))
</script>

<template>
  <UiModal v-model="open" side :title="deal ? deal.title : t('crm.deals.new')" :dismissible="!saving">
    <form :id="id" class="space-y-4" novalidate @submit.prevent="save">
      <UiInput v-model="form.title" required :label="t('crm.deals.title')" :placeholder="deal ? undefined : t('crm.deals.titleHint')" :error="errors.title" :disabled="!mayManage" dir="auto" maxlength="160" autocomplete="off" />
      <div v-if="deal" class="space-y-1">
        <p class="font-medium">{{ t('crm.deals.customer') }}</p>
        <component :is="mayOpen ? NuxtLink : 'div'" :to="mayOpen ? `/contacts/${deal.contact.id}` : undefined" class="flex min-h-11 items-center gap-2 rounded-control border border-line px-2.5" :class="mayOpen ? 'hover:bg-surface-hover' : ''">
          <UiAvatar :id="deal.contact.id" :name="name" size="xs" /><span class="min-w-0 flex-1 truncate"><bdi>{{ name }}</bdi></span><UiIcon v-if="mayOpen" name="chevronRight" :size="14" class="text-muted" />
        </component>
      </div>
      <CustomerPick v-else v-model="customer" :label="t('crm.deals.customer')" :error="errors.customer" />
      <CurrencyNotice v-if="!deal" />
      <div class="grid grid-cols-2 gap-3">
        <UiInput v-model="form.value" inputmode="decimal" dir="ltr" :label="t('crm.deals.value')" :suffix="deal?.currency ?? currency" :error="errors.value" :disabled="!mayManage || (!deal && !currencyKnown)" maxlength="14" autocomplete="off" />
        <UiDateField v-model="form.close" :label="t('crm.deals.close')" :disabled="!mayManage" />
      </div>
      <UiSelect v-model="stage" :label="t('crm.deals.stage')" :disabled="!mayManage" :options="(deal ? stages : openStages).map((s) => ({ value: s.id, label: s.name }))" />
      <OwnerSelect v-model="form.owner" none :label="t('crm.owner.label')" :disabled="!mayManage" />

      <template v-if="deal">
        <UiAlert v-if="deal.status === 'lost'" tone="info" :title="t('crm.deals.closed.lost', { when: when(deal.closed_at) })">{{ reason ?? t('crm.lost.noReason') }}<span v-if="deal.lost_note" class="block"><bdi>{{ deal.lost_note }}</bdi></span></UiAlert>
        <section v-if="chat || order" class="flex flex-wrap gap-2">
          <UiButton v-if="chat" size="sm" variant="secondary" :to="`/inbox?c=${deal.conversation_id}`"><UiIcon name="chat" :size="14" />{{ t('customers.openChat') }}</UiButton>
          <UiButton v-if="order" size="sm" variant="secondary" :to="`/orders/${deal.order_id}`"><UiIcon name="orders" :size="14" />{{ t('customers.timeline.open.order') }}</UiButton>
        </section>
        <section v-if="mayTasks" class="rounded-card border border-line px-3 py-2.5">
          <div class="flex items-center justify-between gap-2"><h3 class="font-semibold">{{ t('crm.deals.tasks') }}</h3><NuxtLink v-if="can('contacts.tasks.manage')" :to="{ path: '/contacts/tasks', query: { deal: deal.id } }" class="relative text-caption font-medium text-indigo hit-44 hover:underline">{{ t('crm.deals.addTask') }}</NuxtLink></div>
          <p v-if="tasks && !tasks.length" class="mt-1 text-caption text-muted">{{ t('crm.deals.noTasks') }}</p>
          <ul v-else-if="tasks" class="mt-1.5 space-y-1.5">
            <li v-for="x in tasks" :key="x.id" class="flex items-start justify-between gap-2"><NuxtLink :to="{ path: '/contacts/tasks', query: { task: x.id } }" class="min-w-0 hover:underline"><bdi>{{ x.title }}</bdi></NuxtLink><UiChip :tone="x.overdue ? 'bad' : 'mute'" class="shrink-0">{{ when(x.due_at, true) }}</UiChip></li>
          </ul>
        </section>
        <p class="text-caption text-muted">{{ nameOf(deal.created_by) ? t('crm.createdBy', { name: isolate(nameOf(deal.created_by)), when: when(deal.created_at) }) : t('crm.createdOn', { when: when(deal.created_at) }) }}</p>
      </template>
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template #footer>
      <UiButton v-if="deal && mayManage" class="me-auto" variant="danger-quiet" :disabled="saving" @click="remove">{{ t('crm.deals.delete') }}</UiButton>
      <UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t(mayManage ? 'ui.cancel' : 'ui.close') }}</UiButton>
      <UiButton v-if="mayManage" type="submit" :form="id" :loading="saving">{{ t(deal ? 'ui.save' : 'crm.deals.create') }}</UiButton>
    </template>
  </UiModal>
</template>
