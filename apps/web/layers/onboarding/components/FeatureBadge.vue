<script setup lang="ts">
/**
 * The one mark beside the title of a flagged feature's page (M9): New while it is new to this person, else Beta or
 * Pilot when Trik gave it that label. Never two. Put it in UiFrame's `#topbar`:
 *
 *   <FeatureBadge feature="automations" />
 */
const props = defineProps<{ feature: string }>()
const { isNew, detail } = useFeatures()
const state = computed(() => (isNew(props.feature) ? 'new' : detail(props.feature)?.badge ?? null))
</script>

<template><UiFeatureMark v-if="state" :state="state" long /></template>
