<script setup lang="ts">
import type { components } from '~/types/api'
import { CHAT_LINK_SOURCES, MESSAGE_MAX, NAME_MAX, chatLinkBody, chatLinkForm, messageWithRef, validateChatLinkForm, type ChatLinkErrors } from '../utils/chatLinks'

// New or edit a chat link (#139): name, number, the message in Arabic and English, where it is posted, UTM tags.
type ChatLink = components['schemas']['ChatLink']
const props = defineProps<{ link: ChatLink | null }>()
const emit = defineEmits<{ saved: [link: ChatLink] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()
const { active: numbers } = useWhatsAppNumbers()

const form = ref(chatLinkForm(null))
const errors = ref<ChatLinkErrors>({})
const problem = ref('')
const saving = ref(false)
const showUtm = ref(false)
watch(open, (o) => {
  if (!o) return
  form.value = chatLinkForm(props.link, numbers.value[0]?.id ?? '')
  showUtm.value = !!(form.value.utmSource || form.value.utmMedium || form.value.utmCampaign)
  errors.value = {}
  problem.value = ''
})

const numberOptions = computed(() => numbers.value.flatMap((n) => (n.id ? [{ value: n.id, label: n.verified_name ? `${n.verified_name} · ${n.display_phone_number ?? ''}` : (n.display_phone_number ?? n.id) }] : [])))
const sourceOptions = computed(() => [{ value: '', label: t('chatLinks.sources.none') }, ...CHAT_LINK_SOURCES.map((s) => ({ value: s, label: t(`chatLinks.sources.${s}`) }))])
// what the customer will see in WhatsApp (the reference is the link's code; a new link gets one when saved)
const preview = computed(() => messageWithRef(form.value.messageAr || form.value.messageEn, props.link?.code ?? '…'))
const errorText = (key: keyof ChatLinkErrors, max?: number) => (errors.value[key] ? t(`chatLinks.errors.${errors.value[key]}`, { max }) : undefined)

async function save() {
  errors.value = validateChatLinkForm(form.value)
  if (Object.keys(errors.value).length || saving.value) return
  saving.value = true
  problem.value = ''
  try {
    const body = chatLinkBody(form.value)
    const res = props.link
      ? await call(useApi().PATCH('/chat-links/{link}', { params: { ...inWorkspace(), path: { link: props.link.id } }, body }))
      : await call(useApi().POST('/chat-links', { params: inWorkspace(), body }))
    emit('saved', res.data)
    open.value = false
    toast.success(t(props.link ? 'chatLinks.saved' : 'chatLinks.created'))
  } catch (e) {
    if (e instanceof ApiError && e.code === 'chat-link-limit') problem.value = t('chatLinks.errors.limit')
    else if (e instanceof ApiError && e.status === 422) problem.value = t('chatLinks.errors.invalid')
    else problem.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" :title="t(link ? 'chatLinks.editTitle' : 'chatLinks.new')" :dismissible="!saving">
    <form id="chat-link-form" class="space-y-4" novalidate @submit.prevent="save">
      <UiAlert v-if="problem" tone="danger">{{ problem }}</UiAlert>
      <UiInput v-model="form.name" :label="t('chatLinks.form.name')" :placeholder="t('chatLinks.form.namePlaceholder')" :error="errorText('name', NAME_MAX)" dir="auto" required />
      <UiSelect v-if="numberOptions.length > 1" v-model="form.numberId" :label="t('chatLinks.form.number')" :options="numberOptions" />
      <UiTextarea v-model="form.messageAr" :label="t('chatLinks.form.messageAr')" :placeholder="t('chatLinks.form.messageArPlaceholder')" :error="errorText('messageAr', MESSAGE_MAX) ?? errorText('message')" :maxlength="MESSAGE_MAX" dir="rtl" :rows="3" />
      <UiTextarea v-model="form.messageEn" :label="t('chatLinks.form.messageEn')" :placeholder="t('chatLinks.form.messageEnPlaceholder')" :error="errorText('messageEn', MESSAGE_MAX)" :maxlength="MESSAGE_MAX" dir="ltr" :rows="3" />
      <div class="rounded-card bg-paper p-3">
        <p class="text-caption text-muted">{{ t('chatLinks.form.preview') }}</p>
        <p class="mt-1 text-sm whitespace-pre-line" dir="auto" data-message-preview>{{ preview }}</p>
        <p class="mt-2 text-caption text-muted">{{ t('chatLinks.form.refHint') }}</p>
      </div>
      <UiSelect v-model="form.source" :label="t('chatLinks.form.source')" :options="sourceOptions" />
      <UiButton v-if="!showUtm" variant="ghost" size="sm" @click="showUtm = true"><UiIcon name="plus" :size="16" />{{ t('chatLinks.form.addUtm') }}</UiButton>
      <fieldset v-else class="grid gap-3 sm:grid-cols-3">
        <legend class="mb-1.5 text-sm font-medium">{{ t('chatLinks.form.utm') }}</legend>
        <UiInput v-model="form.utmSource" label="utm_source" dir="ltr" />
        <UiInput v-model="form.utmMedium" label="utm_medium" dir="ltr" />
        <UiInput v-model="form.utmCampaign" label="utm_campaign" dir="ltr" />
      </fieldset>
      <UiSwitch v-if="link" v-model="form.active" :label="t('chatLinks.form.active')" :description="t('chatLinks.form.activeHint')" />
    </form>
    <template #footer>
      <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="chat-link-form" :loading="saving">{{ t('chatLinks.save') }}</UiButton>
    </template>
  </UiModal>
</template>
