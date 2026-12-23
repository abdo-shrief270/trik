<script setup lang="ts">
/** Who did it: a letter and a name. An email is shown by the part before the @ (the whole address is its title). */
const props = defineProps<{ name?: string | null; plain?: boolean }>()
const { t } = useI18n()
const system = computed(() => !props.name || props.name === 'system')
const short = computed(() => (props.name ?? '').split('@')[0]!)
</script>

<template>
  <span v-if="system" class="text-muted">{{ t('users.sec.system') }}</span>
  <span v-else class="inline-flex max-w-full items-center gap-2" :title="name ?? undefined">
    <UiAvatar v-if="!plain" :id="name!" :name="short" size="xs" />
    <bdi class="min-w-0 truncate">{{ short }}</bdi>
  </span>
</template>
