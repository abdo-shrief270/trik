<script setup lang="ts">
/**
 * "Was this guide helpful?" There is nowhere to send the answer yet, so this draws nothing until an endpoint is
 * configured (NUXT_PUBLIC_HELP_FEEDBACK_URL). Then it posts the guide, the language and yes/no: no cookie, no
 * visitor id. The endpoint's origin has to be allowed in the edge's connect-src first.
 */
const props = defineProps<{ slug: string }>()
const { t, locale } = useI18n()
const endpoint = String(useRuntimeConfig().public.helpFeedbackUrl || '')
const sent = ref(false)

function answer(helpful: boolean) {
  sent.value = true
  fetch(endpoint, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ guide: props.slug, locale: locale.value, helpful }), credentials: 'omit', keepalive: true }).catch(() => {})
}
</script>

<template>
  <ClientOnly v-if="endpoint">
    <div class="flex flex-wrap items-center justify-between gap-3 border-y border-line py-3">
      <template v-if="!sent">
        <p id="help-feedback" class="font-semibold">{{ t('help.feedback.question') }}</p>
        <div class="flex gap-2" role="group" aria-labelledby="help-feedback">
          <UiButton variant="ghost" @click="answer(true)">{{ t('help.feedback.yes') }}</UiButton>
          <UiButton variant="ghost" @click="answer(false)">{{ t('help.feedback.no') }}</UiButton>
        </div>
      </template>
      <p v-else role="status" class="font-semibold">{{ t('help.feedback.thanks') }}</p>
    </div>
  </ClientOnly>
</template>
