<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, ApiError, type Summary } from '../api'
import { ago, t } from '../i18n'
import Line from './Line.vue'

const props = defineProps<{ summary: Summary }>()
const emit = defineEmits<{ changed: [] }>()

const whatsapp = computed(() => props.summary.connection.whatsapp)
const up = computed(() => whatsapp.value.status === 'connected')
const saving = ref(false)

/** On or off at once, as a switch is; the message itself is chosen on the Confirmation page. */
async function toggle(event: Event) {
  const input = event.currentTarget as HTMLInputElement
  const enabled = input.checked
  saving.value = true
  try {
    await api.saveSettings(props.summary.settings_revision, { enabled })
    shopify.toast.show(t('saved'))
  } catch (e) {
    input.checked = !enabled
    shopify.toast.show(t(e instanceof ApiError && e.status === 409 ? 'changedElsewhere' : 'notSaved'), { isError: true })
  } finally {
    saving.value = false
    emit('changed')
  }
}
</script>

<template>
  <s-section :heading="t('connection')">
    <Line :label="t('store')" :note="up ? (summary.last_order_at ? t('lastOrder', { ago: ago(summary.last_order_at) }) : t('noOrders')) : undefined">
      <s-badge tone="success">{{ t('connected') }}</s-badge>
    </Line>
    <s-divider />
    <Line label="WhatsApp">
      <template v-if="whatsapp.number" #note><bdi dir="ltr">{{ whatsapp.number }}</bdi><template v-if="whatsapp.quality"> · {{ t(`quality_${whatsapp.quality}`) }}</template></template>
      <s-badge :tone="up ? 'success' : 'critical'">{{ t(up ? 'connected' : 'disconnected') }}</s-badge>
    </Line>
    <s-divider />
    <Line :label="t('automatic')">
      <s-switch v-if="up" :label="t('automatic')" labelAccessibilityVisibility="exclusive" :checked="summary.connection.automatic_confirmation" :disabled="saving" @change="toggle" />
      <s-badge v-else tone="warning">{{ t('waiting') }}</s-badge>
    </Line>
  </s-section>
</template>
