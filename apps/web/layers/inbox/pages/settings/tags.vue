<script setup lang="ts">
import type { SettingsColumn } from '../../../settings/utils/phoneTable'
import { useInboxTags, type InboxTag } from '../../composables/useInboxTools'
import type { TagColor } from '../../utils/tools'

// S24, the workspace's conversation tags (#68): add, rename, recolour, delete (inbox.tags.manage). Up to 200.
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const when = useWhen()
const { can } = usePermissions()
const { tags, reload } = useInboxTags()
useHead({ title: () => `${t('settingsNav.tags')} · ${t('brand.name')}` })
const loading = ref(true)
onMounted(async () => {
  await reload()
  loading.value = false
})
const canManage = computed(() => can('inbox.tags.manage'))

const MAX = 200
const { item: editing, panel, dirty, open } = useDirtyPanel<InboxTag>()
const name = ref('')
const color = ref<TagColor>('blue')
const error = ref('')
const saving = ref(false)
watch(editing, (tag) => {
  name.value = tag?.name ?? ''
  color.value = (tag?.color ?? 'blue') as TagColor
  error.value = ''
})
watch([name, color], () => { dirty.value = editing.value !== undefined && (name.value !== (editing.value?.name ?? '') || color.value !== (editing.value?.color ?? 'blue')) })
const search = ref('')
const shown = computed(() => { const q = search.value.trim().toLocaleLowerCase(); return q ? tags.value.filter((x) => x.name.toLocaleLowerCase().includes(q)) : tags.value })
const columns = computed<SettingsColumn[]>(() => [{ id: 'tag', label: t('inbox.tags.one'), primary: true }, { id: 'color', label: t('inbox.tags.color') }, { id: 'added', label: t('profitCosts.added') }])
async function save() {
  const value = name.value.trim()
  error.value = !value ? t('inbox.tags.errors.name') : [...value].length > 40 ? t('inbox.tags.errors.invalid') : ''
  if (error.value || saving.value) return
  saving.value = true
  try {
    const body = { name: value, color: color.value }
    if (editing.value) await call(useApi().PATCH('/inbox/tags/{tag}', { params: { ...inWorkspace(), path: { tag: editing.value.id } }, body }))
    else await call(useApi().POST('/inbox/tags', { params: inWorkspace(), body }))
    await open(undefined, true)
    toast.success(t('inbox.tags.saved'))
    void reload()
  } catch (e) {
    if (e instanceof ApiError && (e.code === 'tag-exists' || e.code === 'too-many-tags')) error.value = t(`inbox.tags.errors.${e.code}`)
    else if (e instanceof ApiError && e.status === 422) error.value = t('inbox.tags.errors.invalid')
    else error.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
async function remove(tag: InboxTag) {
  if (!(await confirm({ title: t('inbox.tags.deleteTitle', { name: tag.name }), body: t('inbox.tags.deleteBody'), confirmLabel: t('inbox.tags.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/inbox/tags/{tag}', { params: { ...inWorkspace(), path: { tag: tag.id } } }))
    await open(undefined, true)
    toast.success(t('inbox.tags.deleted'))
    void reload()
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :title="t('inbox.tags.pageTitle')" :subtitle="t('tagsPage.sub')" panel permission="inbox.conversations.view" :aside-label="t('inbox.tags.one')">
    <template v-if="canManage" #actions><UiButton data-new-tag @click="open(null)"><UiIcon name="plus" :size="16" />{{ t('inbox.tags.new') }}</UiButton></template>
    <UiEmptyState v-if="!loading && !tags.length" variant="first-run" icon="tag" :title="t('inbox.tags.emptyTitle')" :body="t('inbox.tags.emptyBody')">
      <UiButton v-if="canManage" @click="open(null)">{{ t('inbox.tags.new') }}</UiButton>
    </UiEmptyState>
    <template v-else>
      <UiSearchField v-if="tags.length > 6" v-model="search" class="w-full md:w-72" :label="t('tagsPage.search')" :placeholder="t('tagsPage.search')" />
      <SettingsTable card :caption="t('inbox.tags.pageTitle')" :columns="columns" :rows="shown" :clickable="canManage" :current="editing?.id" :loading="loading && !tags.length" :skeleton-rows="5" @row-click="canManage && open($event)">
        <template #cell-tag="{ row }"><button v-if="canManage" type="button" class="relative max-w-full hit-44" data-tag-row :aria-label="t('inbox.tags.editOne', { name: row.name })" @click="open(row)"><InboxTagChip :tag="row" class="!max-w-full" /></button><InboxTagChip v-else :tag="row" class="!max-w-full" /></template>
        <template #cell-color="{ row }">{{ t(`inbox.tags.colors.${row.color}`) }}</template>
        <template #cell-added="{ row }">{{ when(row.created_at) || '—' }}</template>
        <template #empty><UiEmptyState variant="filtered" compact :title="t('inbox.tags.noMatch')"><UiButton size="sm" variant="secondary" @click="search = ''">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState></template>
      </SettingsTable>
      <p class="text-caption text-muted">{{ t('tagsPage.count', { n: formatNumber(tags.length, locale), max: MAX }) }}</p>
    </template>
    <template v-if="editing !== undefined" #aside>
      <UiEndPanel :key="editing?.id ?? 'new'" :title="editing?.name ?? t('inbox.tags.new')" @close="open(undefined)">
        <SettingsCard :title="t('inbox.tags.one')" :level="3" padded>
          <form id="tag-form" class="flex flex-col gap-3" novalidate @submit.prevent="save">
            <UiInput v-model="name" :label="t('inbox.tags.newName')" :placeholder="t('inbox.tags.newPlaceholder')" :hint="t('tagsPage.nameHint')" :error="error || undefined" dir="auto" required />
            <div><p class="mb-1.5 text-caption font-medium">{{ t('inbox.tags.color') }}</p><TagColorPicker v-model="color" /></div>
          </form>
        </SettingsCard>
        <SettingsCard :title="t('tagsPage.preview')" :level="3" padded><InboxTagChip :tag="{ name: name.trim() || t('inbox.tags.newPlaceholder'), color }" /></SettingsCard>
        <template #footer>
          <UiButton size="sm" type="submit" form="tag-form" :disabled="!!editing && !dirty" :loading="saving">{{ t('inbox.tags.save') }}</UiButton>
          <UiButton size="sm" variant="secondary" :disabled="saving" @click="open(undefined)">{{ t('ui.cancel') }}</UiButton>
          <UiButton v-if="editing" class="ms-auto" size="sm" variant="danger-quiet" @click="remove(editing)">{{ t('inbox.tags.delete') }}</UiButton>
        </template>
      </UiEndPanel>
    </template>
  </SettingsFrame>
</template>
