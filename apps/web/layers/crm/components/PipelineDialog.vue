<script setup lang="ts">
import { moveRow } from '../../contacts/utils/customers'
import { REASONS_MAX, STAGES_MAX, hasOpenStage, nameProblems, type ReasonRow, type StageKind, type StageRow } from '../utils/deals'
import type { Pipeline } from '../composables/usePipeline'

/** The pipeline's stages (their order, names, and which close a deal as won or lost) and the lost reasons (W14). */
const props = defineProps<{ pipeline: Pipeline }>()
const emit = defineEmits<{ saved: [Pipeline] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const toast = useToast()
const explain = useCrmError()
const stages = ref<StageRow[]>([])
const reasons = ref<ReasonRow[]>([])
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
const id = useId()
let made = 0
const key = () => `new-${++made}`
const stageRows = (p: Pipeline): StageRow[] => [...p.stages].sort((a, b) => a.position - b.position).map((s) => ({ key: s.id, id: s.id, name: s.name, kind: s.kind, deals: s.deals }))
watch(open, (v) => {
  if (!v) return
  stages.value = stageRows(props.pipeline)
  reasons.value = props.pipeline.lost_reasons.filter((r) => !r.archived).sort((a, b) => a.position - b.position).map((r) => ({ key: r.id, id: r.id, label: r.label }))
  attempted.value = false
  failure.value = ''
}, { immediate: true })
const kinds = computed(() => (['open', 'won', 'lost'] as StageKind[]).map((value) => ({ value, label: t(`crm.pipeline.kind.${value}`) })))
const stageProblems = computed(() => (attempted.value ? nameProblems(stages.value.map((s) => ({ key: s.key, text: s.name })), 60) : {}))
const reasonProblems = computed(() => (attempted.value ? nameProblems(reasons.value.map((r) => ({ key: r.key, text: r.label })), 80) : {}))
const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b)
async function save() {
  attempted.value = true
  failure.value = ''
  await nextTick()
  if (saving.value) return
  if (Object.keys({ ...stageProblems.value, ...reasonProblems.value }).length) return void focusFirstInvalid(document.getElementById(id) ?? document)
  if (!hasOpenStage(stages.value)) return void (failure.value = t('crm.pipeline.needsOpen'))
  const nextStages = stages.value.map((s) => ({ id: s.id, name: s.name.trim(), kind: s.kind }))
  const nextReasons = reasons.value.map((r) => ({ id: r.id, label: r.label.trim() }))
  const nowStages = [...props.pipeline.stages].sort((a, b) => a.position - b.position).map((s) => ({ id: s.id, name: s.name, kind: s.kind }))
  const nowReasons = props.pipeline.lost_reasons.filter((r) => !r.archived).sort((a, b) => a.position - b.position).map((r) => ({ id: r.id, label: r.label }))
  saving.value = true
  try {
    // each list is saved on its own: what went through is kept even when the other is refused
    if (!same(nextStages, nowStages)) {
      const data = (await call(useApi().PUT('/crm/pipeline/stages', { params: inWorkspace(), body: { stages: nextStages } }))).data
      stages.value = stageRows(data) // the new stages have their ids now: saving again must not make them twice
      emit('saved', data)
    }
    if (!same(nextReasons, nowReasons)) emit('saved', (await call(useApi().PUT('/crm/pipeline/lost-reasons', { params: inWorkspace(), body: { reasons: nextReasons } }))).data)
    open.value = false
    toast.success(t('crm.pipeline.saved'))
  } catch (e) {
    failure.value = explain(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" size="lg" :title="t('crm.pipeline.title')" :dismissible="!saving">
    <form :id="id" novalidate @submit.prevent="save">
      <h3 class="font-semibold">{{ t('crm.pipeline.stages') }}</h3>
      <p class="mb-2.5 text-caption text-muted">{{ t('crm.pipeline.stagesHint') }}</p>
      <ol class="space-y-2">
        <li v-for="(s, i) in stages" :key="s.key" class="flex items-start gap-1.5">
          <UiInput v-model="s.name" class="min-w-0 flex-1" :label="t('crm.pipeline.stageName', { n: i + 1 })" hide-label dir="auto" maxlength="60" autocomplete="off" :error="stageProblems[s.key] ? t(`crm.pipeline.problem.${stageProblems[s.key]}`) : undefined" />
          <UiSelect v-model="s.kind" class="w-28 shrink-0" :label="t('crm.pipeline.kindOf', { stage: s.name })" hide-label :options="kinds" />
          <span class="flex shrink-0 max-md:flex-col">
            <UiButton icon="arrowUp" variant="ghost" :label="t('crm.pipeline.up', { name: s.name })" :disabled="i === 0" @click="stages = moveRow(stages, i, -1)" />
            <UiButton icon="arrowDown" variant="ghost" :label="t('crm.pipeline.down', { name: s.name })" :disabled="i === stages.length - 1" @click="stages = moveRow(stages, i, 1)" />
          </span>
          <UiButton icon="trash" variant="ghost" :label="t('crm.pipeline.remove', { name: s.name })" :disabled="s.deals > 0 || stages.length === 1" :title="s.deals ? t('crm.pipeline.holds', { n: formatNumber(s.deals, locale) }, s.deals) : undefined" @click="stages = stages.filter((x) => x.key !== s.key)" />
        </li>
      </ol>
      <UiButton class="mt-2.5" size="sm" variant="secondary" :disabled="stages.length >= STAGES_MAX" @click="stages.push({ key: key(), id: null, name: '', kind: 'open', deals: 0 })"><UiIcon name="plus" :size="14" />{{ t('crm.pipeline.addStage') }}</UiButton>

      <h3 class="mt-6 font-semibold">{{ t('crm.pipeline.reasons') }}</h3>
      <p class="mb-2.5 text-caption text-muted">{{ t('crm.pipeline.reasonsHint') }}</p>
      <ol class="space-y-2">
        <li v-for="(r, i) in reasons" :key="r.key" class="flex items-start gap-1.5">
          <UiInput v-model="r.label" class="min-w-0 flex-1" :label="t('crm.pipeline.reasonName', { n: i + 1 })" hide-label dir="auto" maxlength="80" autocomplete="off" :error="reasonProblems[r.key] ? t(`crm.pipeline.problem.${reasonProblems[r.key]}`) : undefined" />
          <UiButton icon="trash" variant="ghost" :label="t('crm.pipeline.remove', { name: r.label })" @click="reasons = reasons.filter((x) => x.key !== r.key)" />
        </li>
      </ol>
      <UiButton class="mt-2.5" size="sm" variant="secondary" :disabled="reasons.length >= REASONS_MAX" @click="reasons.push({ key: key(), id: null, label: '' })"><UiIcon name="plus" :size="14" />{{ t('crm.pipeline.addReason') }}</UiButton>
      <UiAlert v-if="failure" tone="danger" class="mt-4" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template #footer>
      <UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="id" :loading="saving">{{ t('ui.save') }}</UiButton>
    </template>
  </UiModal>
</template>
