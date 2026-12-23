<script setup lang="ts">
/**
 * The More sheet on the phone: the person at the top, then everything AppMore holds. Closes when the page changes.
 */
const open = defineModel<boolean>({ default: false })
const session = useSessionStore()
const { t } = useI18n()
const route = useRoute()
watch(() => route.fullPath, () => { open.value = false })
</script>

<template>
  <UiSheet v-model="open" :title="t('nav.more')">
    <template #header>
      <div class="flex min-w-0 items-center gap-3">
        <UiAvatar :id="session.user?.id" :name="session.user?.name ?? '?'" size="md" />
        <div class="min-w-0">
          <h2 class="truncate font-semibold">{{ session.user?.name }}</h2>
          <p class="truncate text-caption text-muted" dir="ltr">{{ session.user?.email }}</p>
        </div>
      </div>
    </template>
    <AppMore v-if="open" class="-mx-2 -mt-1" @picked="open = false" />
  </UiSheet>
</template>
