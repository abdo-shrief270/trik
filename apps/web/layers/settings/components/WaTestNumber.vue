<script setup lang="ts">
import type { WaNumber } from '../utils/whatsappSetup'

/**
 * The workspace's test number (#268): a sandbox number that never reaches WhatsApp. Create it, then play a customer
 * ("A customer writes") to try confirmations, replies and templates. Everything it touches is labelled "Test".
 */
const props = defineProps<{ number: WaNumber | null; canManage: boolean }>()
const emit = defineEmits<{ created: [] }>()
const { t } = useI18n()
const toast = useToast()

const creating = ref(false)
async function create() {
  if (creating.value) return
  creating.value = true
  try {
    await call(useApi().POST('/whatsapp/test-number', { params: inWorkspaceOnce() }))
    toast.success(t('whatsapp.testNumber.created'))
    emit('created')
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    creating.value = false
  }
}

const form = reactive({ from: '', name: '', text: '' })
const errors = reactive<{ from?: string; text?: string }>({})
const sending = ref(false)
const sent = ref(false)
async function send() {
  const from = toWesternDigits(form.from).replace(/[\s()+-]/g, '')
  errors.from = /^\d{8,15}$/.test(from) ? undefined : t('whatsapp.testNumber.errors.from')
  errors.text = form.text.trim() ? undefined : t('forms.required')
  if (errors.from || errors.text || sending.value) return
  sending.value = true
  sent.value = false
  try {
    await call(useApi().POST('/whatsapp/test-number/inbound', { params: inWorkspaceOnce(), body: { from, text: form.text.trim(), name: form.name.trim() || null } }))
    sent.value = true
    form.text = ''
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) {
      errors.from = e.field('from') ? t('whatsapp.testNumber.errors.from') : undefined
      errors.text = e.field('text') ? t('whatsapp.testNumber.errors.text') : undefined
      if (!errors.from && !errors.text) toast.error(t('errors.validation-failed'))
    } else toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <SettingsCard :title="t('whatsapp.testNumber.title')" :description="t('whatsapp.testNumber.sub')" padded data-test-number>
    <template #actions>
      <UiChip tone="info">{{ t('whatsapp.list.test') }}</UiChip>
      <UiButton v-if="!props.number && canManage" size="sm" variant="secondary" :loading="creating" data-create-test @click="create">{{ t('whatsapp.testNumber.create') }}</UiButton>
    </template>
    <div class="grid gap-x-8 gap-y-4 md:grid-cols-2">
      <div>
        <p v-if="props.number">{{ t('whatsapp.testNumber.have') }}</p>
        <ul class="list-disc space-y-1 ps-5 text-caption text-muted" :class="props.number ? 'mt-2.5' : ''">
          <li v-for="k in ['safe', 'templates', 'plan'] as const" :key="k">{{ t(`whatsapp.testNumber.points.${k}`) }}</li>
        </ul>
      </div>
      <form v-if="props.number && canManage" class="flex flex-col gap-3" novalidate @submit.prevent="send">
        <div class="grid gap-3 md:grid-cols-2">
          <UiInput v-model="form.from" type="tel" inputmode="tel" dir="ltr" :label="t('whatsapp.testNumber.inbound.from')" :hint="t('whatsapp.testNumber.inbound.fromHint')" placeholder="+20 10 5550 1234" :error="errors.from" />
          <UiInput v-model="form.name" dir="auto" :label="t('whatsapp.testNumber.inbound.name')" :maxlength="80" />
        </div>
        <UiTextarea v-model="form.text" dir="auto" :rows="2" :maxlength="1000" :label="t('whatsapp.testNumber.inbound.text')" :placeholder="t('whatsapp.testNumber.inbound.textPlaceholder')" :error="errors.text" />
        <div class="flex flex-wrap items-center gap-3">
          <UiButton type="submit" variant="secondary" :loading="sending" data-test-inbound><UiIcon name="send" :size="16" />{{ t('whatsapp.testNumber.inbound.send') }}</UiButton>
          <p v-if="sent" class="flex flex-wrap items-center gap-x-2 text-success" role="status">
            <span class="inline-flex items-center gap-1.5 font-medium"><UiIcon name="check" :size="16" />{{ t('whatsapp.testNumber.inbound.sent') }}</span>
            <NuxtLink to="/inbox" class="text-indigo hover:underline">{{ t('whatsapp.testNumber.inbound.open') }}</NuxtLink>
          </p>
        </div>
      </form>
    </div>
  </SettingsCard>
</template>
