<script setup lang="ts">
import type { components } from '~/types/api'
import type { ActionRequest } from './ActionDialog.vue'

/** Maintenance mode (#434): the message in both languages, then turning it on or off with a reason and a fresh code. */
const { t } = useI18n()
const api = useAdminApi()
const { when } = useWhen()
const state = ref<components['schemas']['AdminMaintenance'] | null>(null)
const failed = ref(false)
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  failed.value = false
  try { state.value = (await adminCall(() => api.GET('/admin/maintenance'))).data } catch { if (!quiet) failed.value = true }
}
useLive('announcements', () => load('quiet'))
onMounted(load)
const form = reactive({ message_ar: t('ann.defaultAr'), message_en: t('ann.defaultEn') })
const dialog = ref<ActionRequest | null>(null)
const ready = computed(() => form.message_ar.trim().length >= 3 && form.message_en.trim().length >= 3)
function toggle() {
  const enabled = !state.value!.enabled
  const message = enabled ? { message_ar: form.message_ar.trim(), message_en: form.message_en.trim() } : {}
  dialog.value = {
    title: t(enabled ? 'ann.turnOn' : 'ann.turnOff'), description: t(enabled ? 'ann.maintenanceHint' : 'ann.turnOffHint'), danger: enabled,
    run: async ({ reason }) => {
      state.value = (await adminCall(() => api.PUT('/admin/maintenance', { body: { enabled, ...message, reason } }))).data
      useToast().success(t(enabled ? 'states.done.maintenanceOn' : 'states.done.maintenanceOff'))
    },
  }
}
</script>

<template>
  <HqCard :title="t('ann.maintenance')" :tone="state?.enabled ? 'danger' : 'default'">
    <template v-if="state" #end><UiChip :tone="state.enabled ? 'bad' : 'mute'">{{ state.enabled ? t('ann.on', { when: when(state.since) }) : t('ann.off') }}</UiChip></template>
    <UiErrorState v-if="failed" compact :message="t('states.error.list')" @retry="load" />
    <UiSkeletonRows v-else-if="!state" shape="lines" :rows="3" />
    <template v-else>
      <p class="text-caption text-muted">{{ t('ann.maintenanceHint') }}</p>
      <div class="mt-3 flex flex-col gap-3">
        <template v-if="!state.enabled">
          <UiTextarea v-model="form.message_en" :label="t('ann.messageEn')" :rows="2" dir="ltr" />
          <UiTextarea v-model="form.message_ar" :label="t('ann.messageAr')" :rows="2" dir="rtl" />
        </template>
        <template v-else>
          <p dir="ltr" lang="en">{{ state.message_en }}</p><p dir="rtl" lang="ar">{{ state.message_ar }}</p>
          <p v-if="state.changed_by" class="text-caption text-muted"><HqPerson :name="state.changed_by" plain /></p>
        </template>
        <UiButton block :variant="state.enabled ? 'primary' : 'danger-quiet'" :disabled="!state.enabled && !ready" @click="toggle">{{ t(state.enabled ? 'ann.turnOff' : 'ann.turnOn') }}</UiButton>
      </div>
    </template>
  </HqCard>
  <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" @stale="load()" />
</template>
