<script setup lang="ts">
/**
 * Changing one limit (#424), laid out like ActionDialog: what it is, the new value, a reason (always), and "reset to
 * default" when an override is set. A stale code makes adminCall ask for a fresh one and retry, so step-up is not
 * handled here; a cancelled step-up, the ceiling (only the owner goes above it) and validation are explained.
 */
const props = defineProps<{ limit: LimitView; label: string; target: string; run: (body: { value: number | null; reason: string }) => Promise<void> }>()
const emit = defineEmits<{ close: []; done: [reset: boolean] }>()
const open = ref(true)
watch(open, (v) => { if (!v) emit('close') })

const { t, locale } = useI18n()
const owner = computed(() => useAdminSession().can('platform.limits.above_ceiling'))
const value = ref(String(props.limit.value))
const reason = ref('')
const busy = ref<'save' | 'reset' | null>(null)
const error = ref<LimitMessage | null>(null)

const fmt = (n: number) => formatLimit(n, locale.value)
const parsed = computed(() => parseLimitInput(value.value))
const valueError = computed(() => (value.value.trim() !== '' && !parsed.value.ok ? t(`limits.invalid.${parsed.value.error}`) : undefined))
const over = computed(() => parsed.value.ok && raisesAboveCeiling(parsed.value.value, props.limit.value, props.limit.ceiling))
const reasonOk = computed(() => limitReasonValid(reason.value))
const message = computed(() => (!error.value ? null : 'text' in error.value ? error.value.text : t(error.value.key, error.value.params ?? {})))

async function send(to: number | null) {
  if (!reasonOk.value) return
  busy.value = to === null ? 'reset' : 'save'
  error.value = null
  try {
    await props.run(limitBody(to, reason.value))
    emit('done', to === null)
  } catch (e) {
    error.value = e instanceof ApiError ? limitError(e.problem, fmt(props.limit.ceiling)) : { key: 'errors.generic' }
  } finally {
    busy.value = null
  }
}
function save() {
  if (parsed.value.ok) send(parsed.value.value)
}
</script>

<template>
  <UiModal v-model="open" :title="t('limits.dialog.title', { label })">
    <form class="flex flex-col gap-3" @submit.prevent="save">
      <p><span class="text-muted">{{ t('actions.target') }}</span> <bdi class="font-semibold break-words">{{ target }}</bdi></p>
      <p class="text-muted">{{ limitText(limit.key) ? t(limitText(limit.key)!.hint) : limit.key }}</p>
      <p >
        {{ t('limits.dialog.current', { value: fmt(limit.value) }) }}
        <span class="text-muted">· {{ t('limits.defaultCeiling', { d: fmt(limit.default), c: fmt(limit.ceiling) }) }}</span>
      </p>
      <UiInput v-model="value" :label="t('limits.dialog.value')" :hint="t('limits.dialog.valueHint')" :error="valueError" inputmode="numeric" dir="ltr" />
      <p v-if="over && !message" role="status" class="rounded-control bg-warning-bg px-3 py-2 text-warning">{{ t(owner ? 'limits.dialog.aboveCeilingOwner' : 'limits.dialog.aboveCeiling', { c: fmt(limit.ceiling) }) }}</p>
      <p v-else-if="parsed.ok && parsed.value < limit.value" class="text-muted">{{ t('limits.dialog.lowering') }}</p>
      <UiInput v-model="reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" />
      <p v-if="message" role="alert" class="text-danger">{{ message }}</p>
      <div class="flex flex-wrap justify-end gap-2">
        <UiButton variant="ghost" @click="emit('close')">{{ t('workspace.cancel') }}</UiButton>
        <UiButton
v-if="limit.source === 'override'" variant="secondary" :loading="busy === 'reset'" :disabled="!reasonOk || busy !== null"
          @click="send(null)">{{ t('limits.dialog.reset', { d: fmt(limit.default) }) }}</UiButton>
        <UiButton type="submit" :loading="busy === 'save'" :disabled="!parsed.ok || !reasonOk || busy !== null">{{ t('limits.dialog.save') }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
