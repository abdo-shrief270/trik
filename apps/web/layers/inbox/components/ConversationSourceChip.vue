<script setup lang="ts">
import type { components } from '~/types/api'

// Where this conversation came from (#139, #243): a chat link (the customer sent its reference) or a Click-to-WhatsApp
// ad (Meta's referral). Nothing when unknown, or when the request fails: it is a hint, never a blocker.
type Source = components['schemas']['ConversationSource']
const props = defineProps<{ conversationId: string }>()
const { t } = useI18n()

const source = ref<Source | null>(null)
watch(
  () => props.conversationId,
  async (id) => {
    source.value = null
    if (!id) return
    try {
      const res = await call(useApi().GET('/inbox/conversations/{conversation}/source', { params: { ...inWorkspace(), path: { conversation: id } } }))
      if (id === props.conversationId) source.value = res.data ?? null
    } catch {
      // stays hidden
    }
  },
  { immediate: true },
)

const detail = computed(() => {
  const s = source.value
  if (!s) return ''
  if (s.kind === 'chat_link') return s.chat_link?.name ?? t('inbox.source.deletedLink')
  return s.ad?.headline || (s.ad?.source_type === 'post' ? t('inbox.source.post') : t('inbox.source.adNoTitle'))
})
</script>

<template>
  <p v-if="source" class="mt-3 flex min-w-0 items-center gap-1.5 text-caption" data-conversation-source>
    <span class="text-muted">{{ t('inbox.source.label') }}</span>
    <span class="inline-flex min-w-0 items-center gap-1 rounded-chip bg-info-bg px-2 py-0.5 font-semibold text-info">
      <UiIcon :name="source.kind === 'ad' ? 'megaphone' : 'link'" :size="14" />
      <span class="shrink-0">{{ t(`inbox.source.${source.kind}`) }}</span>
      <span class="truncate font-normal" dir="auto">· {{ detail }}</span>
    </span>
  </p>
</template>
