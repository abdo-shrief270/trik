<script setup lang="ts">
/** A link for a new reel or post: the name in, the link out, copied with one press. Nothing is saved: the name is in the link. */
const props = defineProps<{ used: string[] }>()
const { t } = useI18n()
const site = String(useRuntimeConfig().public.siteUrl)
const typed = ref('')
const language = ref('ar')
const languages = computed(() => (['ar', 'en'] as const).map((l) => ({ value: l, label: t(`reels.make.${l}`) })))
const name = computed(() => reelName(typed.value))
const link = computed(() => (name.value ? reelLink(site, name.value, language.value) : null))
const error = computed(() => (typed.value.trim() && !name.value ? t('reels.make.invalid') : undefined))
async function copy() {
  if (!link.value) return
  try { await navigator.clipboard.writeText(link.value); useToast().success(t('states.copied')) } catch { useToast().error(t('states.copyFailed')) }
}
</script>

<template>
  <form class="flex flex-col gap-3.5" data-reel-form @submit.prevent="copy">
    <UiInput v-model="typed" :label="t('reels.make.name')" :hint="t('reels.make.nameHint')" :error="error" dir="auto" autocomplete="off" maxlength="60" />
    <div><p class="mb-1 font-medium">{{ t('reels.make.page') }}</p><UiSegmented v-model="language" :label="t('reels.make.page')" :options="languages" /></div>
    <div v-if="link" class="rounded-card border border-line bg-surface-page p-3">
      <code class="block rounded-control border border-line bg-surface px-2.5 py-2 font-mono text-xs break-all" dir="ltr">{{ link }}</code>
      <p class="mt-2 text-caption text-muted">{{ props.used.includes(name!) ? t('reels.make.used') : t('reels.make.after') }}</p>
    </div>
    <div><UiButton type="submit" :disabled="!link"><UiIcon name="copy" :size="16" />{{ t('access.copy') }}</UiButton></div>
  </form>
</template>
