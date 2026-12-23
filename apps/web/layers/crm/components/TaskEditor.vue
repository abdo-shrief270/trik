<script setup lang="ts">
import type { Deal } from '../utils/deals'
import { closeDay } from '../utils/deals'
import { isolate } from '../../inbox/utils/bidi'
import { taskPatch, toWall, type Task } from '../utils/tasks'

/**
 * One follow-up (W15): its title, notes, due and reminder times and owner, what it is linked to, and done or cancel.
 * The end panel on a desktop; on a phone it opens under its row.
 */
const props = defineProps<{ task: Task; mayEdit: boolean; mayAssign: boolean; busy?: boolean; deal: Deal | null | undefined }>()
const emit = defineEmits<{ changed: [Task]; status: ['open' | 'done' | 'cancelled'] }>()
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { timeZone } = useWorkspaceSettings()
const whenOf = useWhen()
const { nameOf } = useInboxPeople()
const explain = useCrmError()
const id = useId()
const NuxtLink = resolveComponent('NuxtLink')

const form = reactive({ title: '', notes: '', due: '', remind: '', owner: '' })
const attempted = ref(false)
/** The task being saved: another one may be opened meanwhile, and its form is its own. */
const savingId = ref<string | null>(null)
const saving = computed(() => savingId.value === props.task.id)
const failure = ref('')
function fill() {
  const x = props.task
  Object.assign(form, { title: x.title, notes: x.notes ?? '', due: toWall(x.due_at, timeZone.value), remind: toWall(x.remind_at, timeZone.value), owner: x.owner_id })
  attempted.value = false
  failure.value = ''
}
watch(() => [props.task.id, props.task.updated_at, timeZone.value], fill, { immediate: true })
const locked = computed(() => !props.mayEdit || props.task.status !== 'open' || saving.value)
const patch = computed(() => taskPatch(props.task, form, timeZone.value))
const dirty = computed(() => Object.keys(patch.value).length > 0 || !form.due)
const errors = computed(() => (attempted.value ? { title: !form.title.trim() ? t('forms.required') : [...form.title.trim()].length > 200 ? t('forms.tooLong') : undefined, due: form.due ? undefined : t('forms.required') } : {}))
async function save() {
  attempted.value = true
  failure.value = ''
  await nextTick()
  if (savingId.value) return
  if (Object.values(errors.value).some(Boolean)) return void focusFirstInvalid(document.getElementById(id) ?? document)
  const task = props.task.id
  savingId.value = task
  try {
    const data = (await call(useApi().PATCH('/crm/tasks/{task}', { params: { ...inWorkspace(), path: { task } }, body: patch.value }))).data
    toast.success(t('crm.tasks.saved'))
    emit('changed', data)
  } catch (e) {
    if (props.task.id === task) failure.value = explain(e)
    else toast.error(explain(e))
  } finally {
    savingId.value = null
  }
}
const customer = computed(() => (props.task.contact ? props.task.contact.name || (props.task.contact.phone ? formatPhone(props.task.contact.phone) : '') || t('contacts.noName') : ''))
const by = computed(() => {
  const x = props.task
  const when = whenOf(x.created_at)
  const name = x.created_by === session.user?.id ? t('crm.tasks.you') : nameOf(x.created_by)
  return name ? t('crm.createdBy', { name: isolate(name), when }) : t('crm.createdOn', { when })
})
const showDeal = computed(() => !!props.task.deal_id && can('contacts.deals.view'))
const showChat = computed(() => !!props.task.conversation_id && can('inbox.conversations.view'))
const row = 'flex min-h-11 items-center gap-2.5 py-2 hover:bg-surface-hover'
</script>

<template>
  <form :id="id" class="space-y-3" novalidate @submit.prevent="save">
    <div class="space-y-3 rounded-card border border-line bg-surface p-3">
      <UiInput v-model="form.title" required :label="t('crm.tasks.titleLabel')" :error="errors.title" :disabled="locked" dir="auto" maxlength="200" autocomplete="off" />
      <UiTextarea v-model="form.notes" :label="t('crm.tasks.notes')" :rows="3" :maxlength="2000" :disabled="locked" dir="auto" />
      <WallClockField v-model="form.due" :label="t('crm.tasks.due')" :error="errors.due" :disabled="locked" />
      <WallClockField v-model="form.remind" :label="t('crm.tasks.remind')" :hint="t('crm.tasks.remindHint')" :disabled="locked" />
      <OwnerSelect v-model="form.owner" :label="t('crm.owner.label')" :disabled="locked || !mayAssign" />
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
      <div v-if="dirty && task.status === 'open'" class="flex justify-end gap-2"><UiButton size="sm" variant="ghost" :disabled="saving" @click="fill">{{ t('ui.discard') }}</UiButton><UiButton type="submit" size="sm" :loading="saving">{{ t('ui.save') }}</UiButton></div>
    </div>

    <section v-if="task.contact || showDeal || showChat" class="rounded-card border border-line bg-surface px-3 py-2">
      <h3 class="font-semibold">{{ t('crm.tasks.linked') }}</h3>
      <ul class="mt-1 divide-y divide-line-soft">
        <li v-if="task.contact">
          <component :is="can('contacts.contacts.view') ? NuxtLink : 'div'" :to="can('contacts.contacts.view') ? `/contacts/${task.contact.id}` : undefined" :class="row"><UiAvatar :id="task.contact.id" :name="customer" size="xs" /><span class="min-w-0 flex-1"><span class="block truncate font-medium"><bdi>{{ customer }}</bdi></span><bdi v-if="task.contact.name" dir="ltr" class="text-caption text-muted">{{ formatPhone(task.contact.phone) }}</bdi></span><UiIcon v-if="can('contacts.contacts.view')" name="chevronRight" :size="14" class="text-muted" /></component>
        </li>
        <li v-if="showDeal">
          <NuxtLink :to="{ path: '/contacts/deals', query: { deal: task.deal_id } }" :class="row"><UiIcon name="coin" :size="16" class="mx-1 text-muted" /><span class="min-w-0 flex-1"><span class="block truncate font-medium"><bdi>{{ deal?.title ?? t('crm.tasks.deal') }}</bdi></span><span v-if="deal" class="text-caption text-muted"><bdi>{{ formatMoney({ amount: deal.value, currency: deal.currency }, locale) }}</bdi><template v-if="deal.expected_close_on"> · {{ t('crm.deals.closeBy', { when: closeDay(deal.expected_close_on, locale, todayIn(timeZone)) }) }}</template></span></span><UiIcon name="chevronRight" :size="14" class="text-muted" /></NuxtLink>
        </li>
        <li v-if="showChat">
          <NuxtLink :to="`/inbox?c=${task.conversation_id}`" :class="row"><UiIcon name="chat" :size="16" class="mx-1 text-muted" /><span class="min-w-0 flex-1 font-medium">{{ t('crm.tasks.conversation') }}</span><UiIcon name="chevronRight" :size="14" class="text-muted" /></NuxtLink>
        </li>
      </ul>
    </section>

    <div v-if="mayEdit" class="flex gap-2">
      <template v-if="task.status === 'open'">
        <UiButton class="flex-1 max-md:h-11" :disabled="busy" @click="emit('status', 'done')"><UiIcon name="check" :size="16" />{{ t('crm.tasks.markDone') }}</UiButton>
        <UiButton variant="danger-quiet" class="max-md:h-11" :disabled="busy" @click="emit('status', 'cancelled')">{{ t('crm.tasks.cancel') }}</UiButton>
      </template>
      <UiButton v-else class="flex-1" variant="secondary" :disabled="busy" @click="emit('status', 'open')"><UiIcon name="undo" :size="16" />{{ t('crm.tasks.reopen') }}</UiButton>
    </div>
    <p v-else class="text-caption text-muted">{{ t('crm.tasks.notYours') }}</p>
    <p class="text-caption text-muted">{{ by }}</p>
  </form>
</template>
