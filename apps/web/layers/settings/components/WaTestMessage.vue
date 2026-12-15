<script setup lang="ts">
import type { WaNumber } from '../utils/whatsappSetup'

/**
 * "Check that messages arrive" (#48): sends a test message from the number to the person's own phone. The delivery
 * report coming back is the first webhook for the number, and that is what proves messages reach Trik
 * (`webhook_verified_at`). The form waits for it and says so.
 */
const props = defineProps<{ number: WaNumber }>()
const emit = defineEmits<{ verified: [] }>()
const { t } = useI18n()
const { byId, reload } = useWhatsAppNumbers()

const to = ref('')
const error = ref('')
const sending = ref(false)
/** idle → waiting (sent, no report yet) → late (nothing after two minutes). */
const phase = ref<'idle' | 'waiting' | 'late'>('idle')
const verified = computed(() => !!(byId(props.number.id)?.webhook_verified_at ?? props.number.webhook_verified_at))

let timer: ReturnType<typeof setTimeout> | undefined
let tries = 0
function poll() {
  clearTimeout(timer)
  timer = setTimeout(async () => {
    await reload()
    if (verified.value) return
    if (++tries >= 30) phase.value = 'late'
    else poll()
  }, 4000)
}
onBeforeUnmount(() => clearTimeout(timer))
watch(verified, (v) => {
  if (!v) return
  clearTimeout(timer)
  emit('verified')
})

async function send() {
  const phone = toWesternDigits(to.value).replace(/[\s()-]/g, '')
  error.value = /^\+?\d{8,15}$/.test(phone) ? '' : t('whatsapp.testMessage.invalid')
  if (error.value || sending.value || !props.number.id) return
  sending.value = true
  try {
    await call(useApi().POST('/whatsapp/numbers/{number}/test-message', { params: { ...inWorkspaceOnce(), path: { number: props.number.id } }, body: { to: phone } }))
    phase.value = 'waiting'
    tries = 0
    poll()
  } catch (e) {
    error.value = e instanceof ApiError && e.status === 422 ? t('whatsapp.testMessage.invalid') : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <div>
    <p v-if="verified" class="flex items-center gap-2 font-semibold text-success" role="status" data-webhook="verified">
      <UiIcon name="checkCircle" :size="18" />{{ t('whatsapp.testMessage.verified') }}
    </p>
    <template v-else>
      <form class="flex flex-wrap items-end gap-3" novalidate @submit.prevent="send">
        <UiInput v-model="to" class="min-w-0 flex-1 basis-56" type="tel" inputmode="tel" dir="ltr" autocomplete="tel" :label="t('whatsapp.testMessage.to')" :hint="t('whatsapp.testMessage.toHint')" placeholder="+20 10 1234 5678" :error="error || undefined" />
        <UiButton type="submit" variant="secondary" :loading="sending" class="mb-7">{{ t(phase === 'idle' ? 'whatsapp.testMessage.send' : 'whatsapp.testMessage.again') }}</UiButton>
      </form>
      <p v-if="phase === 'waiting'" class="mt-3 flex items-center gap-2 text-body text-muted" role="status"><UiSpinner />{{ t('whatsapp.testMessage.waiting') }}</p>
      <UiAlert v-else-if="phase === 'late'" class="mt-3" tone="warning" :title="t('whatsapp.testMessage.lateTitle')">{{ t('whatsapp.testMessage.lateBody') }}</UiAlert>
    </template>
  </div>
</template>
