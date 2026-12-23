<script setup lang="ts">
/** Who is responsible, among the team (and "not set" for a deal). Someone who left still shows. */
withDefaults(defineProps<{ label: string; none?: boolean; noneLabel?: string; disabled?: boolean; hideLabel?: boolean }>(), { noneLabel: undefined })
const model = defineModel<string>({ required: true })
const { t } = useI18n()
const session = useSessionStore()
const { members } = useInboxPeople()
</script>

<template>
  <UiSelect
    v-model="model"
    :label="label"
    :hide-label="hideLabel"
    :disabled="disabled"
    :options="[
      ...(none || !model ? [{ value: '', label: noneLabel ?? t('crm.owner.none') }] : []),
      ...(session.user?.id ? [{ value: session.user.id, label: t('crm.owner.you', { name: session.user.name ?? '' }) }] : []),
      ...members.filter((m) => m.user_id && m.user_id !== session.user?.id).map((m) => ({ value: m.user_id!, label: m.name ?? '' })),
      ...(model && model !== session.user?.id && !members.some((m) => m.user_id === model) ? [{ value: model, label: t('crm.owner.gone') }] : []),
    ]"
  />
</template>
