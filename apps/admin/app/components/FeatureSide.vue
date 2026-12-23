<script setup lang="ts">
import type { Feature, FeatureEffect, FormChange, FormProblem } from '~/utils/features'

/** Beside a feature's form (under it on a phone): who has it now and by which rule, the box that saves (what changes, how many workspaces it touches, the reason), and the emergency off. */
defineProps<{ f: Feature; changes: FormChange[]; problems: FormProblem[]; effect: FeatureEffect | null; previewing: boolean; previewFailed: boolean; previewWhy: string | null; removed: string[]; mayChange: boolean; saving: boolean; canSave: boolean; error: string | null }>()
const emit = defineEmits<{ save: []; discard: []; emergency: [] }>()
const reason = defineModel<string>('reason', { required: true })
const withNeeds = defineModel<boolean>('withNeeds', { required: true })
const { t } = useI18n()
const w = useFeatureWords()
</script>

<template>
  <HqCard :title="t('ff.now')">
    <p class="mb-1 text-caption text-muted">{{ t('ff.onOf', { n: w.num(f.on), w: w.num(f.workspaces) }) }}</p>
    <HqFacts><HqFact v-for="r in ruleRows(f.by_rule)" :key="r.rule" :label="w.rule(r.rule)" :value="w.num(r.n)" /></HqFacts>
    <p class="mt-2.5 text-caption text-muted">{{ t('ff.order') }}</p>
  </HqCard>

  <HqCard v-if="mayChange" :title="t('ff.save.title')">
    <p v-if="!changes.length" class="text-muted">{{ t('ff.save.none') }}</p>
    <form v-else class="flex flex-col gap-3" @submit.prevent="emit('save')">
      <p><UiChip tone="warn">{{ t(changes.length === 1 ? 'ff.save.one' : 'ff.save.many', { n: w.num(changes.length) }) }}</UiChip> {{ changes.map((c) => t(`ff.changed.${c}`)).join(t('states.listSep')) }}</p>
      <ul v-if="problems.length" class="flex flex-col gap-1 text-danger"><li v-for="p in problems" :key="p">{{ t(`ff.problems.${p}`) }}</li></ul>
      <p v-else-if="removed.length" class="text-warning">{{ t('ff.removedPlan', { plans: w.planList(removed) }) }}</p>
      <template v-else>
        <FeatureImpact :effect="effect" :busy="previewing" :failed="previewFailed" :reason="previewWhy" />
        <div v-if="effect?.needs?.length || withNeeds" class="rounded-control border border-warning/40 bg-warning-bg p-3 text-warning">
          <p v-if="effect?.needs?.length">{{ t('ff.needsOff', { list: effect.needs.map((n) => t('ff.needsOffOne', { feature: w.name(n.feature ?? ''), n: w.num(n.workspaces) })).join(t('states.listSep')) }) }}</p>
          <UiCheckbox v-model="withNeeds" class="mt-2" :label="t('ff.withNeeds')" />
        </div>
      </template>
      <UiTextarea v-model="reason" :label="t('actions.reason')" :hint="t('ff.save.reasonHint')" :rows="2" :maxlength="500" dir="auto" />
      <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
      <UiButton type="submit" block :loading="saving" :disabled="!canSave">{{ t('ui.save') }}</UiButton>
      <UiButton variant="ghost" block :disabled="saving" @click="emit('discard')">{{ t('ui.discard') }}</UiButton>
      <p class="flex items-start gap-1.5 text-caption text-muted"><UiIcon name="lock" :size="12" class="mt-[3px] shrink-0" />{{ t('ff.save.wide') }}</p>
    </form>
  </HqCard>

  <HqCard v-if="mayChange" :title="t(f.emergency_at ? 'ff.where.stopped' : 'ff.emergency.off')" tone="danger">
    <template v-if="f.emergency_at"><p>{{ t('ff.emergency.liftBody') }}</p></template>
    <template v-else>
      <p>{{ t('ff.emergency.body') }}</p>
      <ul class="mt-2 list-disc ps-5 text-caption text-muted">
        <li>{{ t('ff.emergency.waiting') }}</li>
        <li v-if="f.needed_by.length">{{ t('ff.emergency.also', { list: f.needed_by.map(w.name).join(t('states.listSep')) }) }}</li>
        <li>{{ t('ff.emergency.data') }}</li>
      </ul>
    </template>
    <UiButton class="mt-3" block data-emergency :variant="f.emergency_at ? 'secondary' : 'danger-quiet'" @click="emit('emergency')"><UiIcon :name="f.emergency_at ? 'undo' : 'ban'" :size="14" />{{ t(f.emergency_at ? 'ff.emergency.lift' : 'ff.emergency.off') }}</UiButton>
    <p class="mt-2 text-caption text-muted">{{ t('ff.emergency.asks') }}</p>
  </HqCard>
</template>
