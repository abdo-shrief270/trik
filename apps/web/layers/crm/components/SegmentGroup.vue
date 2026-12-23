<script setup lang="ts">
import { MAX_LEVELS, SEGMENT_EDITOR, isGroup, type DraftGroup } from '../utils/segments'

/** A group of rules: all of them or any of them, with rules and groups inside (three levels). The top group has no frame. */
const props = withDefaults(defineProps<{ group: DraftGroup; level?: number; joiner?: string }>(), { level: 1, joiner: '' })
const editor = inject(SEGMENT_EDITOR)!
const { t } = useI18n()
const wide = useBreakpoint('md')
const match = computed({ get: () => props.group.match as string, set: (v) => editor.setMatch(props.group.id, v as 'all' | 'any') })
const options = computed(() => [{ value: 'all', label: t('crm.segments.all'), disabled: editor.readonly }, { value: 'any', label: t('crm.segments.any'), disabled: editor.readonly }])
const joinerOf = (i: number) => (i === 0 ? t('crm.segments.where') : t(props.group.match === 'any' ? 'crm.segments.or' : 'crm.segments.and'))
</script>

<template>
  <div :class="level > 1 ? 'rounded-card border border-indigo/30 bg-surface-selected p-2.5 md:ms-12' : ''" role="group" :aria-label="t('crm.segments.group', { n: level })">
    <div class="flex flex-wrap items-center gap-2" :class="level > 1 ? 'mb-2.5' : 'mb-3'">
      <h2 v-if="level === 1" class="text-title font-semibold max-md:basis-full">{{ t('crm.segments.who') }}</h2>
      <span v-else class="w-9 shrink-0 text-end text-caption text-muted">{{ joiner }}</span>
      <UiSegmented v-model="match" :label="t('crm.segments.match')" :options="options" :block="!wide && level === 1" />
      <UiButton v-if="level > 1 && !editor.readonly" class="ms-auto" icon="trash" variant="ghost" size="sm" :label="t('crm.segments.removeGroup')" @click="editor.remove(group.id)" />
    </div>
    <div class="space-y-2">
      <template v-for="(node, i) in group.rules" :key="node.id">
        <SegmentGroup v-if="isGroup(node)" :group="node" :level="level + 1" :joiner="joinerOf(i)" />
        <SegmentRule v-else :rule="node" :joiner="joinerOf(i)" />
      </template>
      <p v-if="!group.rules.length" class="text-muted" :class="level > 1 ? 'md:ms-11' : ''">{{ t(level > 1 ? 'crm.segments.emptyGroup' : 'crm.segments.everyone') }}</p>
    </div>
    <div v-if="!editor.readonly" class="mt-2.5 flex flex-wrap items-center gap-2 md:ms-12">
      <UiButton size="sm" variant="secondary" :disabled="editor.full" :data-add-rule="level" @click="editor.addRule(group.id)"><UiIcon name="plus" :size="14" />{{ t('crm.segments.addRule') }}</UiButton>
      <UiButton v-if="level < MAX_LEVELS" size="sm" variant="secondary" :disabled="editor.full" @click="editor.addGroup(group.id)">{{ t('crm.segments.addGroup') }}</UiButton>
      <slot />
    </div>
  </div>
</template>
