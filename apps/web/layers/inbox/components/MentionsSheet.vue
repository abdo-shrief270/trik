<script setup lang="ts">
import { useMentions, type InboxMention } from '../composables/useInboxTools'

/** Where you were mentioned in a note, newest first. Opening one goes to its conversation and marks it read. */
defineProps<{ nameOf: (id?: string | null) => string | null }>()
const emit = defineEmits<{ open: [InboxMention] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const toast = useToast()
const mentions = useMentions()

watch(open, (v) => v && mentions.load(), { immediate: true })
// a new mention while the list is open
const soon = settle(() => open.value && mentions.load())
onRealtime((e) => e.type === 'mention.created' && soon())

const unread = computed(() => mentions.items.value.filter((m) => !m.read_at).length)
const marking = ref(false)
async function readAll() {
  marking.value = true
  try {
    await mentions.markRead('all')
  } catch {
    toast.error(t('errors.generic'))
  } finally {
    marking.value = false
  }
}
function pick(m: InboxMention) {
  if (!m.read_at) mentions.markRead([m.id]).catch(() => {})
  emit('open', m)
  open.value = false
}
</script>

<template>
  <UiSheet v-model="open" :title="t('inbox.mentions.title')">
    <div v-if="mentions.loading.value && !mentions.items.value.length" class="space-y-3" aria-busy="true">
      <UiSkeleton v-for="i in 4" :key="i" class="h-16 w-full !rounded-card" />
    </div>
    <UiErrorState v-else-if="mentions.error.value" compact :message="t(problemMessageKey(mentions.error.value.problem))" :request-id="mentions.error.value.problem.requestId" @retry="mentions.load()" />
    <UiEmptyState v-else-if="!mentions.items.value.length" compact icon="bell" :title="t('inbox.mentions.empty.title')" :body="t('inbox.mentions.empty.body')" />
    <template v-else>
      <div class="mb-2 flex items-center justify-between gap-3">
        <p class="text-sm text-muted">{{ unread ? t('inbox.mentions.unread', { n: formatNumber(unread, locale) }) : t('inbox.mentions.allRead') }}</p>
        <UiButton v-if="unread" variant="ghost" size="sm" :loading="marking" @click="readAll">{{ t('inbox.mentions.readAll') }}</UiButton>
      </div>
      <ul class="divide-y divide-line">
        <li v-for="m in mentions.items.value" :key="m.id">
          <button type="button" class="flex w-full items-start gap-3 rounded-control px-2 py-3 text-start hover:bg-paper" @click="pick(m)">
            <span class="mt-2 size-2 shrink-0 rounded-chip" :class="m.read_at ? 'bg-transparent' : 'bg-indigo'" aria-hidden="true" />
            <span class="min-w-0 flex-1">
              <span class="flex items-baseline justify-between gap-2">
                <span class="truncate" :class="m.read_at ? 'font-medium' : 'font-bold'" dir="auto">{{ nameOf(m.author_id) ?? t('inbox.teammate') }}</span>
                <time class="shrink-0 text-xs text-muted" :datetime="m.created_at">{{ shortTime(m.created_at, locale) }}</time>
              </span>
              <span v-if="m.customer_name" class="mt-0.5 flex items-center gap-1 text-xs text-muted" data-mention-customer><UiIcon name="inbox" :size="12" class="shrink-0" /><span class="truncate">{{ t('inbox.mentions.inChat') }} <bdi class="font-semibold">{{ m.customer_name }}</bdi></span></span>
              <span class="mt-0.5 line-clamp-2 text-sm break-words" :class="m.read_at ? 'text-muted' : 'text-ink'" dir="auto">{{ m.excerpt }}</span>
              <span v-if="!m.read_at" class="sr-only">{{ t('inbox.mentions.unreadOne') }}</span>
            </span>
          </button>
        </li>
      </ul>
      <UiButton v-if="mentions.hasMore.value" class="mt-3" block variant="secondary" size="sm" :loading="mentions.loading.value" @click="mentions.load(true)">{{ t('ui.pagination.more') }}</UiButton>
    </template>
  </UiSheet>
</template>
