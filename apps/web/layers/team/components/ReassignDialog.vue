<script setup lang="ts">
import type { components } from '~/types/api'
import { assigneeNow } from '../../inbox/utils/inbox'

/** Give one or more waiting conversations to someone else, or put them back in the queue (POST …/reassign, audited). */
type Agent = components['schemas']['SupervisionLive']['agents'][number]
const props = defineProps<{ conversations: string[]; from: string; agents: Agent[] }>()
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ moved: [] }>()
const { t, num } = useReportText()
const toast = useToast()
const QUEUE = 'queue'
const to = ref('')
const busy = ref(false)
watch(open, (on) => { if (on) to.value = '' })
const choices = computed(() => props.agents.filter((a) => a.user_id !== props.from).map((a) => ({
  id: a.user_id, name: a.name ?? t('reports.agents.unnamed'), status: a.status,
  load: a.effective_capacity ? t('reports.live.of', { n: num(a.open_conversations), max: num(a.effective_capacity) }) : num(a.open_conversations),
})))
async function save() {
  if (!to.value || busy.value) return
  busy.value = true
  let done = 0
  let failure = ''
  let taken = 0
  // one at a time: each move is its own audited action, and one that fails doesn't stop the rest
  for (const conversation of props.conversations) {
    try {
      await call(useApi().POST('/team/supervision/conversations/{conversation}/reassign', { params: { ...inWorkspace(), path: { conversation } }, body: { assignee_id: to.value === QUEUE ? null : to.value, expected_user_id: props.from } }))
      done++
    } catch (e) {
      const now = assigneeNow(e)
      if (now !== undefined) {
        taken++
        const name = now === null ? null : props.agents.find((a) => a.user_id === now)?.name ?? t('reports.agents.unnamed')
        failure = name === null ? t('reports.live.takenByNobody') : t('reports.live.takenBy', { name })
        continue
      }
      failure = e instanceof ApiError ? t(e.code === 'assignee-cannot-view' ? 'reports.live.cannotView' : problemMessageKey(e.problem)) : t('errors.generic')
    }
  }
  busy.value = false
  if (failure) toast.error(done ? `${t('reports.live.movedSome', { n: num(done), all: num(props.conversations.length) })} ${failure}` : failure)
  else toast.success(t(done === 1 ? 'reports.live.moved' : 'reports.live.movedAll', { n: num(done) }, done))
  open.value = false
  if (done || taken) emit('moved') // the list is not what it was
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="conversations.length > 1 ? t('reports.live.reassignAll', { n: num(conversations.length) }) : t('reports.live.reassign')" :dismissible="!busy">
    <fieldset class="space-y-1" :disabled="busy">
      <legend class="mb-2 text-muted">{{ t('reports.live.reassignTo') }}</legend>
      <label v-for="c in [...choices, { id: QUEUE, name: t('reports.live.backToQueue'), status: '', load: '' }]" :key="c.id" class="flex min-h-11 cursor-pointer items-center gap-3 rounded-control border px-3 py-1.5 has-focus-visible:outline-2 has-focus-visible:outline-indigo" :class="to === c.id ? 'border-indigo bg-surface-selected' : 'border-line hover:bg-surface-hover'">
        <input v-model="to" type="radio" name="reassign-to" :value="c.id" class="accent-indigo">
        <span class="min-w-0 flex-1 truncate font-medium"><bdi>{{ c.name }}</bdi></span>
        <span v-if="c.status" class="text-caption text-muted">{{ t(`agentStatus.${c.status}`, c.status) }} · {{ t('reports.live.chats', { v: c.load }, c.load) }}</span>
      </label>
    </fieldset>
    <template #footer><UiButton variant="ghost" :disabled="busy" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton :disabled="!to" :loading="busy" @click="save">{{ t('reports.live.reassign') }}</UiButton></template>
  </UiModal>
</template>
