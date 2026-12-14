<script setup lang="ts">
import { useInboxTags, type InboxTag } from '../../composables/useInboxTools'
import type { TagColor } from '../../utils/tools'

// The workspace's conversation tags (#68): add, rename, recolour, delete (inbox.tags.manage). Up to 200.
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()
const { tags, reload } = useInboxTags()
useHead({ title: () => `${t('settingsNav.tags')} · ${t('brand.name')}` })
const loading = ref(true)
onMounted(async () => {
  await reload()
  loading.value = false
})
const canManage = computed(() => can('inbox.tags.manage'))

const open = ref(false)
const editing = ref<InboxTag | null>(null)
const name = ref('')
const color = ref<TagColor>('blue')
const error = ref('')
const saving = ref(false)
function start(tag: InboxTag | null) {
  editing.value = tag
  name.value = tag?.name ?? ''
  color.value = (tag?.color ?? 'blue') as TagColor
  error.value = ''
  open.value = true
}
async function save() {
  const value = name.value.trim()
  error.value = !value ? t('inbox.tags.errors.name') : [...value].length > 40 ? t('inbox.tags.errors.invalid') : ''
  if (error.value || saving.value) return
  saving.value = true
  try {
    const body = { name: value, color: color.value }
    if (editing.value) await call(useApi().PATCH('/inbox/tags/{tag}', { params: { ...inWorkspace(), path: { tag: editing.value.id } }, body }))
    else await call(useApi().POST('/inbox/tags', { params: inWorkspace(), body }))
    open.value = false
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
    toast.success(t('inbox.tags.deleted'))
    void reload()
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}
</script>

<template>
  <SettingsFrame>
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 class="flex items-center gap-1 text-h2 font-bold">{{ t('inbox.tags.pageTitle') }}<UiHelp :title="t('help.tags.title')" :text="t('help.tags.body')" :href="helpUrl('inbox-tags', locale)" /></h2>
        <p class="mt-1 text-body text-muted">{{ t('inbox.tags.pageSub') }}</p>
      </div>
      <UiButton v-if="canManage" @click="start(null)"><UiIcon name="plus" :size="16" />{{ t('inbox.tags.new') }}</UiButton>
    </header>

    <UiSkeleton v-if="loading && !tags.length" class="mt-6 h-40 w-full !rounded-card" />
    <UiCard v-else-if="!tags.length" class="mt-6">
      <UiEmptyState variant="first-run" icon="tag" :title="t('inbox.tags.emptyTitle')" :body="t('inbox.tags.emptyBody')">
        <UiButton v-if="canManage" @click="start(null)">{{ t('inbox.tags.new') }}</UiButton>
      </UiEmptyState>
    </UiCard>
    <template v-else>
      <p class="mt-6 text-caption text-muted">{{ t('inbox.tags.countOf', { n: formatNumber(tags.length, locale), max: formatNumber(200, locale) }) }}</p>
      <ul class="mt-2 divide-y divide-line rounded-card border border-line bg-surface">
        <li v-for="tag in tags" :key="tag.id" class="flex items-center gap-3 px-4 py-2" data-tag-row>
          <InboxTagChip :tag="tag" class="!max-w-none min-w-0 !text-sm" />
          <span class="flex-1" />
          <span class="text-caption text-muted max-sm:hidden">{{ t(`inbox.tags.colors.${tag.color}`) }}</span>
          <template v-if="canManage">
            <UiButton variant="ghost" size="sm" :aria-label="t('inbox.tags.editOne', { name: tag.name })" @click="start(tag)">{{ t('inbox.tags.edit') }}</UiButton>
            <UiButton icon="trash" variant="ghost" size="sm" :label="t('inbox.tags.deleteOne', { name: tag.name })" @click="remove(tag)" />
          </template>
        </li>
      </ul>
    </template>

    <UiModal v-model="open" size="sm" :title="t(editing ? 'inbox.tags.editTitle' : 'inbox.tags.new')" :dismissible="!saving">
      <form id="tag-form" class="space-y-4" novalidate @submit.prevent="save">
        <UiInput v-model="name" :label="t('inbox.tags.newName')" :placeholder="t('inbox.tags.newPlaceholder')" :error="error || undefined" dir="auto" required />
        <div>
          <p class="mb-1.5 text-sm font-medium">{{ t('inbox.tags.color') }}</p>
          <TagColorPicker v-model="color" />
        </div>
        <p class="flex items-center gap-2 text-sm text-muted">{{ t('inbox.tags.preview') }} <InboxTagChip :tag="{ name: name.trim() || t('inbox.tags.newPlaceholder'), color }" /></p>
      </form>
      <template #footer>
        <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="tag-form" :loading="saving">{{ t('inbox.tags.save') }}</UiButton>
      </template>
    </UiModal>
  </SettingsFrame>
</template>
