<script setup lang="ts">
import type { components } from '~/types/api'
import { itemKeys } from '../utils/team'

/** The quality checklists (W29, #280): their items and weights, a new one, archiving. Reviews already made keep their score. */
type Checklist = components['schemas']['QualityChecklist']
defineProps<{ checklists: Checklist[] }>()
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ changed: [] }>()
const MAX = 20
const { t, num, count } = useReportText()
const { can } = usePermissions()
const toast = useToast()
const manage = computed(() => can('team.quality.manage'))
interface Draft { id: string | null; name: string; items: { uid: number; key?: string; label: string; weight: string }[] }
const draft = ref<Draft | null>(null)
const problem = ref('')
const saving = ref(false)
let uid = 0
watch(open, () => { draft.value = null; problem.value = '' })
const blank = () => ({ uid: ++uid, label: '', weight: '1' })
function edit(c?: Checklist) {
  problem.value = ''
  draft.value = c ? { id: c.id, name: c.name, items: c.items.map((i) => ({ uid: ++uid, key: i.key, label: i.label, weight: String(i.weight ?? 1) })) } : { id: null, name: '', items: [blank(), blank(), blank()] }
}
const weights = Array.from({ length: 10 }, (_, i) => String(i + 1))
async function put(c: { id: string | null; name: string; items: Checklist['items']; archived?: boolean }) {
  saving.value = true
  problem.value = ''
  try {
    const body = { name: c.name, items: c.items }
    if (c.id) await call(useApi().PUT('/team/quality/checklists/{checklist}', { params: { ...inWorkspace(), path: { checklist: c.id } }, body: { ...body, ...(c.archived === undefined ? {} : { archived: c.archived }) } }))
    else await call(useApi().POST('/team/quality/checklists', { params: inWorkspace(), body }))
    toast.success(t('reports.quality.checklists.saved'))
    draft.value = null
    emit('changed')
  } catch (e) {
    const text = e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic')
    if (draft.value) problem.value = text
    else toast.error(text)
  } finally {
    saving.value = false
  }
}
function save() {
  const d = draft.value
  if (!d) return
  const items = d.items.filter((i) => i.label.trim())
  if (!d.name.trim()) return void (problem.value = t('reports.quality.checklists.nameMissing'))
  if (!items.length) return void (problem.value = t('reports.quality.checklists.itemsMissing'))
  const keys = itemKeys(items)
  void put({ id: d.id, name: d.name.trim(), items: items.map((i, n) => ({ key: keys[n]!, label: i.label.trim(), weight: Number(i.weight) })) })
}
</script>

<template>
  <UiModal v-model="open" :title="draft ? t(draft.id ? 'reports.quality.checklists.edit' : 'reports.quality.checklists.new') : t('reports.quality.checklists.title')" :dismissible="!saving">
    <form v-if="draft" id="checklist" class="space-y-3.5" novalidate @submit.prevent="save">
      <UiInput v-model="draft.name" :label="t('reports.quality.checklists.name')" :maxlength="80" autocomplete="off" />
      <fieldset class="space-y-2">
        <legend class="mb-1 font-medium">{{ t('reports.quality.checklists.items') }}</legend>
        <div v-for="(i, n) in draft.items" :key="i.uid" class="flex items-start gap-2">
          <UiInput v-model="i.label" class="min-w-0 flex-1" hide-label :label="t('reports.quality.checklists.item', { n: num(n + 1) })" :placeholder="t('reports.quality.checklists.item', { n: num(n + 1) })" :maxlength="200" autocomplete="off" />
          <UiSelect v-model="i.weight" class="w-20 shrink-0" hide-label :label="t('reports.quality.checklists.weight', { n: num(n + 1) })" :options="weights.map((w) => ({ value: w, label: `× ${w}` }))" />
          <UiButton icon="x" variant="ghost" :label="t('reports.quality.checklists.remove', { n: num(n + 1) })" :disabled="draft.items.length < 2" @click="draft.items.splice(n, 1)" />
        </div>
        <UiButton size="sm" variant="secondary" :disabled="draft.items.length >= MAX" @click="draft.items.push(blank())"><UiIcon name="plus" :size="14" />{{ t('reports.quality.checklists.add') }}</UiButton>
      </fieldset>
      <p class="text-caption text-muted">{{ t('reports.quality.checklists.weightHelp') }}</p>
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
    </form>
    <template v-else>
      <p v-if="!checklists.length" class="text-muted">{{ t('reports.quality.noChecklists') }}</p>
      <ul class="divide-y divide-line-soft"><li v-for="c in checklists" :key="c.id" class="flex items-center justify-between gap-3 py-2.5"><span class="min-w-0"><bdi class="font-semibold break-words" :class="{ 'text-muted': c.archived }">{{ c.name }}</bdi><span class="block text-caption text-muted">{{ count('items', c.items.length) }}<template v-if="c.archived"> · {{ t('reports.quality.checklists.archived') }}</template></span></span><span v-if="manage" class="flex shrink-0 gap-1.5"><UiButton size="sm" variant="secondary" :disabled="saving" @click="edit(c)">{{ t('reports.quality.checklists.change') }}</UiButton><UiButton size="sm" variant="ghost" :disabled="saving" @click="put({ ...c, archived: !c.archived })">{{ t(c.archived ? 'reports.quality.checklists.restore' : 'reports.quality.checklists.archive') }}</UiButton></span></li></ul>
    </template>
    <template #footer>
      <template v-if="draft"><UiButton variant="ghost" :disabled="saving" @click="draft = null">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="checklist" :loading="saving">{{ t('results.save') }}</UiButton></template>
      <template v-else><UiButton variant="ghost" @click="open = false">{{ t('ui.close') }}</UiButton><UiButton v-if="manage" @click="edit()"><UiIcon name="plus" :size="14" />{{ t('reports.quality.checklists.new') }}</UiButton></template>
    </template>
  </UiModal>
</template>
