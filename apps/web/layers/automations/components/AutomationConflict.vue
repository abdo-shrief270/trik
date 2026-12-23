<script setup lang="ts">
/**
 * Someone saved this automation after it was opened here (409 `automation-changed`): whose version is newer, and the two
 * ways on. Closing it changes nothing: the edits stay on the page, unsaved.
 */
const { conflict, decide, busy } = useAutomationEditorContext()
const { t } = useI18n()
const when = useWhen()
const open = computed({ get: () => conflict.value !== null, set: (v) => { if (!v) decide(null) } })
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('automations.conflict.title')">
    <div v-if="conflict" class="space-y-2" data-automation-conflict>
      <p>{{ t('automations.conflict.newer', { name: conflict.current.name, when: when(conflict.current.updated_at, true) }) }}</p>
      <p class="text-muted">{{ t(busy === 'publish' ? 'automations.conflict.choosePublish' : 'automations.conflict.choose') }}</p>
    </div>
    <template #footer>
      <UiButton variant="ghost" @click="decide(null)">{{ t('ui.cancel') }}</UiButton>
      <UiButton variant="secondary" data-take-theirs @click="decide('theirs')">{{ t('automations.conflict.take') }}</UiButton>
      <UiButton data-keep-mine @click="decide('mine')">{{ t('automations.conflict.mine') }}</UiButton>
    </template>
  </UiModal>
</template>
