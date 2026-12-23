<script setup lang="ts">
import type { components } from '~/types/api'
import { BUTTON_COLOURS, GREETING_MAX, buttonBody, buttonErrors, buttonForm, buttonPreview, type ButtonColour, type ButtonLanguage, type ButtonPosition } from '../utils/chatLinks'

// The website chat button (#139): which chat link it opens, the corner, the colour, a greeting; a live preview and
// the one line to paste on the seller's site.
type ChatLink = components['schemas']['ChatLink']
type WebsiteButton = components['schemas']['WebsiteButton']
const props = defineProps<{ links: ChatLink[]; canManage: boolean }>()
defineEmits<{ newLink: [] }>()
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()

const button = ref<WebsiteButton | null>(null)
const form = ref(buttonForm(null))
const error = ref<ApiError | null>(null)
const problem = ref('')
const saving = ref(false)
async function load() {
  error.value = null
  try {
    const res = await call(useApi().GET('/website-button', { params: inWorkspace() }))
    button.value = res.data
    form.value = buttonForm(res.data)
    if (!form.value.chatLinkId) form.value.chatLinkId = props.links.find((l) => l.active && l.source === 'website')?.id ?? props.links.find((l) => l.active)?.id ?? ''
  } catch (e) {
    if (e instanceof ApiError) error.value = e
    else throw e
  }
}
watch(() => session.workspaceId, () => void load(), { immediate: true })

const errors = computed(() => buttonErrors(form.value))
const linkOptions = computed(() => props.links.filter((l) => l.active || l.id === form.value.chatLinkId).map((l) => ({ value: l.id, label: l.name })))
const positions = computed(() => (['right', 'left'] as ButtonPosition[]).map((p) => ({ value: p, label: t(`chatLinks.button.positions.${p}`), disabled: !props.canManage })))
const colours = computed(() => (Object.keys(BUTTON_COLOURS) as ButtonColour[]).map((c) => ({ value: c, label: t(`chatLinks.button.colours.${c}`), disabled: !props.canManage })))
const languages = computed(() => (['auto', 'ar', 'en'] as ButtonLanguage[]).map((l) => ({ value: l, label: t(`chatLinks.button.languages.${l}`) })))
const pageLang = ref<'ar' | 'en'>(locale.value === 'en' ? 'en' : 'ar')
const preview = computed(() => buttonPreview(form.value, pageLang.value))

async function save() {
  if (Object.keys(errors.value).length || saving.value) return
  saving.value = true
  problem.value = ''
  try {
    const res = await call(useApi().PUT('/website-button', { params: inWorkspace(), body: buttonBody(form.value) }))
    button.value = res.data
    form.value = buttonForm(res.data)
    toast.success(t('chatLinks.button.saved'))
  } catch (e) {
    problem.value = e instanceof ApiError && e.status === 422 ? t('chatLinks.button.invalid') : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
async function copySnippet() {
  if (!button.value?.snippet) return
  try {
    await navigator.clipboard.writeText(button.value.snippet)
    toast.success(t('chatLinks.button.copied'))
  } catch {
    toast.error(t('chatLinks.copyFailed'))
  }
}
</script>

<template>
  <UiErrorState v-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" @retry="load" />
  <UiSkeleton v-else-if="!button" class="h-72 w-full !rounded-card" />
  <UiCard v-else-if="!links.length">
    <UiEmptyState icon="link" :title="t('chatLinks.button.needLinkTitle')" :body="t('chatLinks.button.needLinkBody')">
      <UiButton v-if="canManage" @click="$emit('newLink')">{{ t('chatLinks.new') }}</UiButton>
    </UiEmptyState>
  </UiCard>
  <div v-else class="grid grid-cols-[minmax(0,1fr)] gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
    <UiCard class="min-w-0" :title="t('chatLinks.button.title')" :description="t('chatLinks.button.sub')">
      <form id="website-button-form" class="space-y-4" novalidate @submit.prevent="save">
        <UiAlert v-if="problem" tone="danger">{{ problem }}</UiAlert>
        <UiSwitch v-model="form.enabled" :label="t('chatLinks.button.enabled')" :description="t('chatLinks.button.enabledHint')" :disabled="!canManage" />
        <UiSelect v-model="form.chatLinkId" :label="t('chatLinks.button.link')" :options="linkOptions" :placeholder="t('chatLinks.button.linkPlaceholder')" :disabled="!canManage" :error="errors.link && form.chatLinkId === '' && button.configured ? t('chatLinks.button.linkRequired') : undefined" />
        <div class="flex flex-wrap gap-x-6 gap-y-4">
          <div>
            <p class="mb-1.5 text-sm font-medium" aria-hidden="true">{{ t('chatLinks.button.position') }}</p>
            <UiSegmented v-model="form.position" :label="t('chatLinks.button.position')" :options="positions" />
          </div>
          <div>
            <p class="mb-1.5 text-sm font-medium" aria-hidden="true">{{ t('chatLinks.button.colour') }}</p>
            <UiSegmented v-model="form.colour" :label="t('chatLinks.button.colour')" :options="colours" />
          </div>
        </div>
        <UiTextarea v-model="form.greetingAr" :label="t('chatLinks.button.greetingAr')" :placeholder="t('chatLinks.button.greetingArPlaceholder')" :maxlength="GREETING_MAX" dir="rtl" :rows="2" :disabled="!canManage" />
        <UiTextarea v-model="form.greetingEn" :label="t('chatLinks.button.greetingEn')" :placeholder="t('chatLinks.button.greetingEnPlaceholder')" :maxlength="GREETING_MAX" dir="ltr" :rows="2" :disabled="!canManage" />
        <UiSelect v-model="form.language" :label="t('chatLinks.button.language')" :options="languages" :disabled="!canManage" />
        <div v-if="canManage" class="flex justify-end">
          <UiButton type="submit" :loading="saving" :disabled="!form.chatLinkId">{{ t('chatLinks.button.save') }}</UiButton>
        </div>
      </form>
    </UiCard>

    <div class="min-w-0 space-y-6">
      <UiCard :title="t('chatLinks.button.preview')">
        <div class="space-y-3">
          <UiSegmented v-model="pageLang" size="sm" :label="t('chatLinks.button.previewPage')" :options="[{ value: 'ar', label: t('chatLinks.button.languages.ar') }, { value: 'en', label: t('chatLinks.button.languages.en') }]" />
          <!-- a sketch of a shop page with the button where the script puts it -->
          <div class="relative h-56 overflow-hidden rounded-card border border-line bg-paper" :dir="preview.lang === 'ar' ? 'rtl' : 'ltr'" aria-hidden="true" data-button-preview data-theme="light">
            <div class="space-y-2 p-4">
              <div class="h-3 w-2/3 rounded bg-ink/10" />
              <div class="h-3 w-1/2 rounded bg-ink/10" />
              <div class="mt-4 h-16 w-full rounded bg-ink/5" />
            </div>
            <div class="absolute bottom-3 flex flex-col gap-2" :class="preview.side === 'left' ? 'left-3 items-start' : 'right-3 items-end'">
              <p v-if="preview.greeting" class="max-w-44 rounded-xl bg-white px-3 py-2 text-xs leading-snug text-[#111827] shadow-md" :dir="preview.lang === 'ar' ? 'rtl' : 'ltr'" data-preview-greeting>{{ preview.greeting }}</p>
              <span class="flex size-11 items-center justify-center rounded-full shadow-md" :class="form.colour === 'light' ? 'border border-line' : ''" :style="{ background: preview.background }">
                <svg viewBox="0 0 24 24" class="size-6" :fill="preview.icon"><path d="M12 2C6.48 2 2 6.03 2 11c0 2.4 1.05 4.58 2.77 6.2L4 22l4.93-1.6c.98.29 2.01.45 3.07.45 5.52 0 10-4.03 10-9.05S17.52 2 12 2z" /></svg>
              </span>
            </div>
          </div>
        </div>
      </UiCard>

      <UiCard :title="t('chatLinks.button.install')" :description="button.snippet ? t('chatLinks.button.installSub') : t('chatLinks.button.installFirst')">
        <div v-if="button.snippet" class="space-y-3">
          <pre class="overflow-x-auto rounded-card bg-paper p-3 text-xs" dir="ltr" data-snippet><code>{{ button.snippet }}</code></pre>
          <UiButton variant="secondary" size="sm" @click="copySnippet"><UiIcon name="copy" :size="16" />{{ t('chatLinks.button.copy') }}</UiButton>
          <p class="text-caption text-muted">{{ t('chatLinks.button.installHint') }}</p>
        </div>
      </UiCard>
    </div>
  </div>
</template>
