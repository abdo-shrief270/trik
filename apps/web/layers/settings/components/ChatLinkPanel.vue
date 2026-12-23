<script setup lang="ts">
import type { components } from '~/types/api'
import { linkQrSvg, qrFileName, CHAT_LINK_SOURCES, MESSAGE_MAX, NAME_MAX, chatLinkBody, chatLinkForm, messageWithRef, validateChatLinkForm, type ChatLinkErrors } from '../utils/chatLinks'

/**
 * S13's end panel: a chat link (#139): name, number, the message in Arabic and English, where it is posted, UTM tags,
 * and its QR code, drawn in the browser. The code holds the link with ?v=q, so scans count apart from clicks.
 */
type ChatLink = components['schemas']['ChatLink']
const props = defineProps<{ link: ChatLink | null; mayEdit: boolean }>()
const emit = defineEmits<{ close: []; saved: [link: ChatLink]; remove: [link: ChatLink]; dirty: [boolean] }>()
const { t, locale } = useI18n()
const toast = useToast()
const { active: numbers } = useWhatsAppNumbers()

const form = ref(chatLinkForm(props.link, numbers.value[0]?.id ?? ''))
const original = ref(JSON.stringify(form.value))
// the numbers may arrive after the panel opened
watch(() => numbers.value[0]?.id, (id) => {
  if (!props.link && !form.value.numberId && id) {
    const clean = !dirty.value
    form.value.numberId = id
    if (clean) original.value = JSON.stringify(form.value)
  }
})
const dirty = computed(() => JSON.stringify(form.value) !== original.value)
watch(dirty, (v) => emit('dirty', v))
const errors = ref<ChatLinkErrors>({})
const problem = ref('')
const saving = ref(false)
const showUtm = ref(!!(form.value.utmSource || form.value.utmMedium || form.value.utmCampaign))

const numberOptions = computed(() => numbers.value.flatMap((n) => (n.id ? [{ value: n.id, label: n.verified_name ? `${n.verified_name} · ${n.display_phone_number ?? ''}` : (n.display_phone_number ?? n.id) }] : [])))
const sourceOptions = computed(() => [{ value: '', label: t('chatLinks.sources.none') }, ...CHAT_LINK_SOURCES.map((s) => ({ value: s, label: t(`chatLinks.sources.${s}`) }))])
// what the customer will see in WhatsApp (the reference is the link's code; a new link gets one when saved)
const preview = computed(() => messageWithRef(form.value.messageAr || form.value.messageEn, props.link?.code ?? '…'))
const errorText = (key: keyof ChatLinkErrors, max?: number) => (errors.value[key] ? t(`chatLinks.errors.${errors.value[key]}`, { max }) : undefined)

async function save() {
  errors.value = validateChatLinkForm(form.value)
  if (Object.keys(errors.value).length) {
    await nextTick()
    return void focusFirstInvalid()
  }
  if (saving.value) return
  saving.value = true
  problem.value = ''
  try {
    const all = chatLinkBody(form.value)
    const res = props.link
      ? await call(useApi().PATCH('/chat-links/{link}', { params: { ...inWorkspace(), path: { link: props.link.id } }, body: onlyChanges(chatLinkBody(chatLinkForm(props.link, '')), all) })) // the row's switch may have been used since
      : await call(useApi().POST('/chat-links', { params: inWorkspace(), body: all }))
    original.value = JSON.stringify(form.value)
    emit('dirty', false)
    emit('saved', res.data)
    toast.success(t(props.link ? 'chatLinks.saved' : 'chatLinks.created'))
  } catch (e) {
    if (e instanceof ApiError && e.code === 'chat-link-limit') problem.value = t('chatLinks.errors.limit')
    else if (e instanceof ApiError && e.status === 422) problem.value = t('chatLinks.errors.invalid')
    else problem.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}

// ---- the QR code
const svg = computed(() => (props.link ? linkQrSvg(props.link.qr_url) : ''))

function download(blob: Blob, name: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
function downloadSvg() {
  if (!props.link) return
  download(new Blob([svg.value], { type: 'image/svg+xml' }), qrFileName(props.link.name, props.link.code, 'svg'))
}
// PNG at 1024 px: drawn from the SVG on a canvas (a blob: image, allowed by the app's CSP)
async function downloadPng() {
  const link = props.link
  if (!link) return
  const url = URL.createObjectURL(new Blob([svg.value], { type: 'image/svg+xml' }))
  try {
    const img = new Image()
    await new Promise<void>((resolve, reject) => {
      img.onload = () => resolve()
      img.onerror = () => reject(new Error('qr'))
      img.src = url
    })
    const canvas = document.createElement('canvas')
    canvas.width = canvas.height = 1024
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new Error('qr')
    ctx.imageSmoothingEnabled = false
    ctx.drawImage(img, 0, 0, 1024, 1024)
    const png = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'))
    if (!png) throw new Error('qr')
    download(png, qrFileName(link.name, link.code, 'png'))
  } catch {
    toast.error(t('chatLinks.qrFailed'))
  } finally {
    URL.revokeObjectURL(url)
  }
}
</script>

<template>
  <UiEndPanel :title="link?.name ?? t('chatLinks.new')" @close="emit('close')">
    <template v-if="link" #subtitle><bdi dir="ltr">{{ link.url.replace(/^https?:\/\//, '') }}</bdi></template>
    <dl v-if="link" class="grid grid-cols-2 gap-x-4 gap-y-2 rounded-card border border-line bg-surface p-3.5" data-chat-link-stats>
      <div v-for="s in (['clicks', 'visitors', 'conversations', 'orders'] as const)" :key="s"><dt class="text-caption text-muted">{{ t(`chatLinks.stats.${s}`) }}</dt><dd class="font-semibold tabular-nums">{{ formatNumber(link.stats[s], locale) }}</dd></div>
    </dl>
    <SettingsCard :title="t('settingsUi.links.link')" :level="3" padded>
      <fieldset class="contents" :disabled="!mayEdit">
      <form id="chat-link-form" class="flex flex-col gap-3" novalidate @submit.prevent="save">
      <UiAlert v-if="problem" tone="danger">{{ problem }}</UiAlert>
      <UiInput v-model="form.name" :label="t('chatLinks.form.name')" :placeholder="t('chatLinks.form.namePlaceholder')" :error="errorText('name', NAME_MAX)" dir="auto" required />
      <UiSelect v-if="numberOptions.length > 1" v-model="form.numberId" :label="t('chatLinks.form.number')" :options="numberOptions" />
      <UiTextarea v-model="form.messageAr" :label="t('chatLinks.form.messageAr')" :placeholder="t('chatLinks.form.messageArPlaceholder')" :error="errorText('messageAr', MESSAGE_MAX) ?? errorText('message')" :maxlength="MESSAGE_MAX" dir="rtl" :rows="3" />
      <UiTextarea v-model="form.messageEn" :label="t('chatLinks.form.messageEn')" :placeholder="t('chatLinks.form.messageEnPlaceholder')" :error="errorText('messageEn', MESSAGE_MAX)" :maxlength="MESSAGE_MAX" dir="ltr" :rows="3" />
      <div class="rounded-card bg-surface-sunken p-3">
        <p class="text-caption text-muted">{{ t('chatLinks.form.preview') }}</p>
        <p class="mt-1 text-caption whitespace-pre-line" dir="auto" data-message-preview>{{ preview }}</p>
        <p class="mt-2 text-caption text-muted">{{ t('chatLinks.form.refHint') }}</p>
      </div>
      <UiSelect v-model="form.source" :label="t('chatLinks.form.source')" :options="sourceOptions" />
      <UiButton v-if="!showUtm" variant="ghost" size="sm" @click="showUtm = true"><UiIcon name="plus" :size="16" />{{ t('chatLinks.form.addUtm') }}</UiButton>
      <fieldset v-else class="grid gap-3">
        <legend class="mb-1.5 text-caption font-medium">{{ t('chatLinks.form.utm') }}</legend>
        <UiInput v-model="form.utmSource" label="utm_source" dir="ltr" />
        <UiInput v-model="form.utmMedium" label="utm_medium" dir="ltr" />
        <UiInput v-model="form.utmCampaign" label="utm_campaign" dir="ltr" />
      </fieldset>
    </form>
      </fieldset>
    </SettingsCard>
    <SettingsCard v-if="link" :title="t('chatLinks.qr')" :description="t('chatLinks.qrHint')" :level="3" padded>
      <!-- dark on white in every theme: scanners need the contrast -->
      <!-- eslint-disable-next-line vue/no-v-html -- an SVG we drew ourselves from the link (uqr) -->
      <div role="img" :aria-label="t('chatLinks.qrAlt', { name: link.name })" class="mx-auto w-40 rounded-card border border-line bg-surface p-2" data-theme="light" data-qr v-html="svg" />
      <div class="mt-3 flex justify-center gap-2">
        <UiButton size="sm" variant="secondary" @click="downloadSvg"><UiIcon name="download" :size="14" />SVG</UiButton>
        <UiButton size="sm" variant="secondary" @click="downloadPng"><UiIcon name="download" :size="14" />PNG</UiButton>
      </div>
    </SettingsCard>
    <template v-if="mayEdit" #footer>
      <UiButton size="sm" type="submit" form="chat-link-form" :disabled="!dirty && !!link" :loading="saving">{{ t('settingsUi.links.save') }}</UiButton>
      <UiButton size="sm" variant="secondary" :disabled="saving" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="link" class="ms-auto" size="sm" variant="danger-quiet" @click="emit('remove', link)">{{ t('settingsUi.delete') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
