<script setup lang="ts">
import { useQuickReplies, type QuickReply } from '../../composables/useInboxTools'
import { cleanShortcut } from '../../utils/tools'

// Quick replies (#64): saved answers the team inserts by typing `/` in a chat. Shared ones belong to the team
// (inbox.quick_replies.manage); personal ones only their owner sees.
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()
const quick = useQuickReplies()
useHead({ title: () => `${t('settingsNav.quickReplies')} · ${t('brand.name')}` })
onMounted(() => quick.load(true))

const canShare = computed(() => can('inbox.quick_replies.manage'))
const canUse = computed(() => can('inbox.conversations.reply'))
const mayEdit = (r: QuickReply) => (r.shared ? canShare.value : true)
const shared = computed(() => quick.list.value.filter((r) => r.shared))
const personal = computed(() => quick.list.value.filter((r) => !r.shared))
const VARIABLES = ['customer_name', 'order_number', 'order_total', 'tracking_link'] as const

const open = ref(false)
const editing = ref<QuickReply | null>(null)
const form = reactive({ title: '', shortcut: '', body_ar: '', body_en: '', shared: false })
const errors = reactive<{ title?: string; shortcut?: string; body?: string }>({})
const failure = ref('')
const saving = ref(false)
function start(r: QuickReply | null) {
  editing.value = r
  Object.assign(form, { title: r?.title ?? '', shortcut: r?.shortcut ?? '', body_ar: r?.body_ar ?? '', body_en: r?.body_en ?? '', shared: r?.shared ?? false })
  Object.assign(errors, { title: undefined, shortcut: undefined, body: undefined })
  failure.value = ''
  open.value = true
}
async function save() {
  const shortcut = cleanShortcut(form.shortcut)
  errors.title = form.title.trim() ? undefined : t('inbox.quick.form.errors.title')
  errors.shortcut = shortcut ? undefined : t('inbox.quick.form.errors.shortcut')
  errors.body = form.body_ar.trim() || form.body_en.trim() ? undefined : t('inbox.quick.form.errors.body')
  failure.value = ''
  if (errors.title || errors.shortcut || errors.body || !shortcut || saving.value) return
  saving.value = true
  const body = { title: form.title.trim(), shortcut, body_ar: form.body_ar.trim() || null, body_en: form.body_en.trim() || null, shared: form.shared }
  try {
    if (editing.value) await call(useApi().PATCH('/inbox/quick-replies/{quickReply}', { params: { ...inWorkspace(), path: { quickReply: editing.value.id } }, body }))
    else await call(useApi().POST('/inbox/quick-replies', { params: inWorkspace(), body }))
    open.value = false
    toast.success(t('inbox.quick.saved'))
    void quick.load(true)
  } catch (e) {
    if (e instanceof ApiError && e.code === 'shortcut-taken') errors.shortcut = t('inbox.quick.form.errors.taken')
    else if (e instanceof ApiError && e.code === 'too-many-quick-replies') failure.value = t('inbox.quick.form.errors.tooMany')
    else if (e instanceof ApiError && e.status === 422 && e.field('shortcut')) errors.shortcut = t('inbox.quick.form.errors.shortcut')
    else failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
async function remove(r: QuickReply) {
  if (!(await confirm({ title: t('inbox.quick.deleteTitle', { name: r.title }), body: t('inbox.quick.deleteBody'), confirmLabel: t('inbox.quick.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/inbox/quick-replies/{quickReply}', { params: { ...inWorkspace(), path: { quickReply: r.id } } }))
    toast.success(t('inbox.quick.deleted'))
    void quick.load(true)
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}
const used = (r: QuickReply) => (r.usage_count ? t(`inbox.quick.used.${pluralForm(r.usage_count, locale.value)}`, { n: formatNumber(r.usage_count, locale.value) }) : t('inbox.quick.neverUsed'))
</script>

<template>
  <SettingsFrame>
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 class="flex items-center gap-1 text-h2 font-bold">{{ t('inbox.quick.title') }}<UiHelp :title="t('help.quick.title')" :text="t('help.quick.body')" :href="helpUrl('quick-replies', locale)" /></h2>
        <p class="mt-1 text-body text-muted">{{ t('inbox.quick.sub') }}</p>
      </div>
      <UiButton v-if="canUse" @click="start(null)"><UiIcon name="plus" :size="16" />{{ t('inbox.quick.new') }}</UiButton>
    </header>

    <div v-if="quick.loading.value && !quick.list.value.length" class="mt-6 space-y-3" aria-busy="true"><UiSkeleton v-for="i in 3" :key="i" class="h-20 w-full !rounded-card" /></div>
    <UiErrorState v-else-if="quick.error.value" class="mt-6" :message="t(problemMessageKey(quick.error.value.problem))" :request-id="quick.error.value.problem.requestId" @retry="quick.load(true)" />
    <UiCard v-else-if="!quick.list.value.length" class="mt-6">
      <UiEmptyState variant="first-run" icon="rules" :title="t('inbox.quick.emptyTitle')" :body="t('inbox.quick.emptyBody')" :steps="[t('inbox.quick.step1'), t('inbox.quick.step2')]" :learn-more-href="helpUrl('quick-replies', locale)" :learn-more-label="t('ui.help.guide')">
        <UiButton v-if="canUse" @click="start(null)">{{ t('inbox.quick.new') }}</UiButton>
      </UiEmptyState>
    </UiCard>
    <template v-else>
      <section v-for="group in [{ id: 'shared', items: shared }, { id: 'personal', items: personal }]" :key="group.id" class="mt-6">
        <h3 class="text-title font-semibold">{{ t(`inbox.quick.group.${group.id}`) }}</h3>
        <p class="mt-0.5 text-caption text-muted">{{ t(`inbox.quick.groupSub.${group.id}`) }}</p>
        <p v-if="!group.items.length" class="mt-3 rounded-card border border-line bg-surface px-4 py-3 text-sm text-muted">{{ t(`inbox.quick.groupEmpty.${group.id}`) }}</p>
        <ul v-else class="mt-3 space-y-3">
          <li v-for="r in group.items" :key="r.id" class="rounded-card border border-line bg-surface p-4" data-quick-reply>
            <div class="flex flex-wrap items-start justify-between gap-2">
              <div class="min-w-0 flex-1">
                <p class="flex flex-wrap items-center gap-2">
                  <span class="rounded-md bg-surface-sunken px-1.5 py-0.5 text-sm font-semibold" dir="ltr">/{{ r.shortcut }}</span>
                  <span class="font-semibold break-words" dir="auto">{{ r.title }}</span>
                </p>
                <p class="mt-1.5 line-clamp-2 text-sm break-words whitespace-pre-wrap text-muted" dir="auto">{{ (locale === 'ar' ? r.body_ar || r.body_en : r.body_en || r.body_ar) ?? '' }}</p>
                <p class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-caption text-muted">
                  <span>{{ used(r) }}</span>
                  <span v-if="r.last_used_at">{{ t('inbox.quick.lastUsed', { when: formatDate(r.last_used_at, locale, 'medium') }) }}</span>
                  <span>{{ [r.body_ar ? t('inbox.quick.langAr') : '', r.body_en ? t('inbox.quick.langEn') : ''].filter(Boolean).join(' · ') }}</span>
                </p>
              </div>
              <div v-if="mayEdit(r)" class="flex shrink-0 gap-1">
                <UiButton variant="ghost" size="sm" :aria-label="t('inbox.quick.editOne', { name: r.title })" @click="start(r)">{{ t('inbox.quick.edit') }}</UiButton>
                <UiButton icon="trash" variant="ghost" size="sm" :label="t('inbox.quick.deleteOne', { name: r.title })" @click="remove(r)" />
              </div>
            </div>
          </li>
        </ul>
      </section>
    </template>

    <UiModal v-model="open" :title="t(editing ? 'inbox.quick.editTitle' : 'inbox.quick.new')" :dismissible="!saving">
      <form id="quick-reply" class="space-y-4" novalidate @submit.prevent="save">
        <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
        <UiInput v-model="form.title" :label="t('inbox.quick.form.title')" :placeholder="t('inbox.quick.form.titlePlaceholder')" :error="errors.title" dir="auto" required />
        <UiInput v-model="form.shortcut" :label="t('inbox.quick.form.shortcut')" prefix="/" dir="ltr" :hint="t('inbox.quick.form.shortcutHint')" :error="errors.shortcut" required />
        <UiTextarea v-model="form.body_ar" :label="t('inbox.quick.form.bodyAr')" :rows="4" :maxlength="4096" dir="rtl" :error="errors.body" />
        <UiTextarea v-model="form.body_en" :label="t('inbox.quick.form.bodyEn')" :rows="4" :maxlength="4096" dir="ltr" />
        <div class="rounded-card bg-surface-sunken px-4 py-3 text-sm">
          <p class="font-semibold">{{ t('inbox.quick.form.variables') }}</p>
          <ul class="mt-1.5 space-y-1 text-muted">
            <li v-for="v in VARIABLES" :key="v" class="flex flex-wrap gap-x-2"><code class="font-semibold text-ink" dir="ltr">{{ `\{\{${v}\}\}` }}</code><span>{{ t(`inbox.quick.vars.${v}`) }}</span></li>
          </ul>
        </div>
        <UiSwitch v-if="canShare" v-model="form.shared" :label="t('inbox.quick.form.shared')" :description="t('inbox.quick.form.sharedHint')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="quick-reply" :loading="saving">{{ t('inbox.quick.save') }}</UiButton>
      </template>
    </UiModal>
  </SettingsFrame>
</template>
