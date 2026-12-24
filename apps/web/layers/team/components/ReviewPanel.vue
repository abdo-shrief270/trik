<script setup lang="ts">
import type { components } from '~/types/api'
import { reviewScore, scoreTone, type Answer } from '../utils/team'

/**
 * Review a conversation (W29, #280): pick a checklist, answer each item (met, not met, doesn't apply), leave a comment. With
 * `review` it shows one already made: reviews can't be changed, their score stays even when the checklist does.
 */
type Checklist = components['schemas']['QualityChecklist']
type Review = components['schemas']['QualityReview']
type Conversation = components['schemas']['Conversation']
const props = withDefaults(defineProps<{ agent: { id: string; name: string }; checklists: Checklist[]; review?: Review | null; inline?: boolean }>(), { review: null, inline: false })
const emit = defineEmits<{ close: []; saved: [] }>()
const { t, num, locale } = useReportText()
const { can } = usePermissions()
const { enabled } = useFeatures()
const toast = useToast()

const seeChats = () => !props.review && can('inbox.conversations.view') && enabled('inbox')
const chats = useReportExtra('review-chats', seeChats, () => useApi().GET('/inbox/conversations', { params: { ...inWorkspace(), query: { assignee: props.agent.id, status: 'all', per_page: 30 } } }), [() => props.agent.id])
const chatName = (c: Conversation) => c.contact?.name ?? c.identity?.name ?? formatPhone(c.contact?.phone)
const chatOptions = computed(() => [{ value: '', label: t('reports.quality.noChat') }, ...(chats.data.value?.data ?? []).map((c) => ({ value: c.id!, label: [chatName(c), c.last_message?.at ? formatDate(c.last_message.at, locale.value, 'short') : ''].filter(Boolean).join(' · ') }))])

const active = computed(() => props.checklists.filter((c) => !c.archived))
const checklistId = ref('')
const conversation = ref('')
const answers = ref<Record<string, Answer>>({})
const comment = ref('')
const problem = ref('')
watch(() => [props.agent.id, props.review?.id], () => {
  checklistId.value = props.review?.checklist_id ?? active.value[0]?.id ?? ''
  conversation.value = props.review?.conversation_id ?? ''
  answers.value = { ...(props.review?.answers ?? {}) }
  comment.value = props.review?.comment ?? ''
  problem.value = ''
}, { immediate: true })
watch(active, (list) => { if (!checklistId.value) checklistId.value = list[0]?.id ?? '' })
const checklist = computed(() => props.checklists.find((c) => c.id === checklistId.value) ?? null)
function choose(id: string) { checklistId.value = id; answers.value = {} }
const score = computed(() => reviewScore(checklist.value?.items ?? [], answers.value))
const total = computed(() => props.review?.score ?? score.value.score)
const CHOICES = [{ v: true, k: 'met' }, { v: false, k: 'notMet' }, { v: null, k: 'na' }] as const
const options = computed(() => CHOICES.map((c) => ({ value: c.k as string, label: t(`reports.quality.${c.k}`) })))
const valueOf = (key: string) => CHOICES.find((c) => key in answers.value && c.v === answers.value[key])?.k ?? ''
const setAnswer = (key: string, k: string) => { answers.value = { ...answers.value, [key]: CHOICES.find((c) => c.k === k)!.v } }

type Body = { checklist_id: string; agent_id: string; conversation_id: string | null; answers: Record<string, Answer>; comment: string | null }
const attempt = useAttempt((key: string, body: Body) => call(useApi().POST('/team/quality/reviews', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body })))
const saving = attempt.busy
async function save() {
  problem.value = ''
  if (!checklist.value) return
  if (score.value.open) return void (problem.value = t(`reports.quality.unanswered.${pluralForm(score.value.open, locale.value)}`, { n: num(score.value.open) }))
  if (score.value.score === null) return void (problem.value = t('reports.quality.allNa'))
  try {
    const res = await attempt.run({ checklist_id: checklist.value.id, agent_id: props.agent.id, conversation_id: conversation.value || null, answers: answers.value, comment: comment.value.trim() || null })
    if (!res) return
    toast.success(t('reports.quality.saved', { score: num(res.data.score) }))
    emit('saved')
  } catch (e) {
    problem.value = e instanceof ApiError ? t(e.code === 'self-review' ? 'reports.quality.self' : problemMessageKey(e.problem)) : t('errors.generic')
  }
}
const Panel = resolveComponent('UiEndPanel')
</script>

<template>
  <component :is="inline ? 'div' : Panel" v-bind="inline ? {} : { title: t(review ? 'reports.quality.review' : 'reports.quality.reviewTitle'), subtitle: review ? `${agent.name} · ${formatDateTime(review.created_at, locale)}` : agent.name }" @close="emit('close')">
    <form class="space-y-3.5" novalidate @submit.prevent="save">
      <UiButton v-if="conversation && can('inbox.conversations.view')" size="sm" variant="secondary" :to="{ path: '/inbox', query: { c: conversation } }"><UiIcon name="chat" :size="14" />{{ t('reports.quality.openChat') }}</UiButton>
      <p v-if="!review && !active.length" class="text-muted">{{ t('reports.quality.noChecklists') }}</p>
      <template v-else>
        <UiSelect v-if="!review && chatOptions.length > 1" v-model="conversation" :label="t('reports.quality.conversation')" :options="chatOptions" />
        <UiSelect v-if="!review" :model-value="checklistId" :label="t('reports.quality.checklist')" :options="active.map((c) => ({ value: c.id, label: c.name }))" @update:model-value="choose" />
        <p v-else class="font-medium"><bdi>{{ checklist?.name ?? t('reports.quality.checklist') }}</bdi></p>
        <div class="rounded-card border border-line bg-surface px-3.5">
          <ul class="divide-y divide-line-soft">
            <li v-for="i in checklist?.items ?? []" :key="i.key" class="py-3">
              <p class="flex items-start justify-between gap-3"><span class="min-w-0 break-words" dir="auto">{{ i.label }}</span><span class="shrink-0 text-caption text-muted">{{ t('reports.quality.weight', { n: num(i.weight ?? 1) }) }}</span></p>
              <UiSegmented v-if="!review" class="mt-1.5 max-md:flex max-md:w-full max-md:[&>button]:h-10 max-md:[&>button]:flex-1" size="sm" :label="i.label" :model-value="valueOf(i.key)" :options="options" @update:model-value="(v) => setAnswer(i.key, v)" />
              <UiChip v-else class="mt-1" :tone="valueOf(i.key) === 'met' ? 'ok' : valueOf(i.key) === 'notMet' ? 'bad' : 'mute'">{{ t(`reports.quality.${valueOf(i.key) || 'na'}`) }}</UiChip>
            </li>
          </ul>
          <p class="flex items-center justify-between gap-3 border-t border-line-soft py-2.5"><span class="text-muted">{{ review ? t('reports.quality.score') : t('reports.quality.points', { n: num(score.met), of: num(score.of) }, score.of) }}</span><UiChip v-if="total !== null" :tone="scoreTone(total)">{{ num(total) }}</UiChip><span v-else class="text-muted">–</span></p>
        </div>
        <UiTextarea v-if="!review" v-model="comment" :label="t('reports.quality.comment', { name: agent.name })" :hint="t('reports.quality.commentHint', { name: agent.name })" :maxlength="2000" :rows="3" />
        <p v-else-if="review.comment" class="break-words whitespace-pre-wrap" dir="auto">{{ review.comment }}</p>
        <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
        <div v-if="!review" class="flex justify-end gap-2 max-md:[&>*]:h-11 max-md:[&>*:last-child]:flex-1"><UiButton variant="secondary" :disabled="saving" @click="emit('close')">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" :loading="saving">{{ t('reports.quality.save') }}</UiButton></div>
        <p v-if="!review" class="text-caption text-muted">{{ t('reports.quality.self') }}</p>
      </template>
    </form>
  </component>
</template>
