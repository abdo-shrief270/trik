<script setup lang="ts">
import type { Message } from '../composables/useInbox'
import { messageView } from '../utils/inbox'

/**
 * One message in the chat (W1). From 768 px every message starts at the reading edge with who and when above it
 * (the customer, a teammate, or Trik for an automatic message); what the shop sent is tinted. On a phone (W1B-M)
 * the shop's messages sit at the start and the customer's at the end, with the time inside the bubble.
 */
const props = withDefaults(defineProps<{ message: Message; senderName?: string | null; contactName?: string; contactId?: string | null; /** Just arrived: it rises into place (M6). A chat that opens does not animate its history. */ fresh?: boolean }>(), { senderName: null, contactName: '', contactId: null, fresh: false })
const emit = defineEmits<{ retry: [Message]; discard: [Message] }>()
const { t, locale } = useI18n()

const out = computed(() => props.message.direction === 'out')
const view = computed(() => messageView(props.message.type ?? 'text', props.message.content as Record<string, unknown> | null))
const time = computed(() => clockTime(props.message.created_at, locale.value))
const failed = computed(() => props.message.status === 'failed' || props.message.local?.state === 'failed')
const sending = computed(() => props.message.local?.state === 'sending')
const automatic = computed(() => out.value && !!props.message.automatic)
const who = computed(() => (out.value ? (automatic.value ? t('inbox.automatic') : props.senderName ?? t('inbox.teammate')) : props.contactName))
const statusLabel = computed(() => (failed.value ? t('inbox.status.failed') : sending.value ? t('inbox.status.sending') : t(`inbox.status.${props.message.status ?? 'queued'}`)))
</script>

<template>
  <div class="flex gap-2.5" :class="[out ? 'max-md:justify-start' : 'max-md:justify-end', fresh ? 'ui-rise' : '']">
    <!-- who: an avatar from 768 px (a bolt for what Trik sent by itself) -->
    <span class="max-md:hidden" aria-hidden="true">
      <span v-if="automatic" class="grid size-[26px] place-items-center rounded-pill bg-indigo-soft text-indigo-strong"><UiIcon name="bolt" :size="14" /></span>
      <UiAvatar v-else :id="out ? message.sent_by ?? undefined : contactId ?? undefined" :name="who" size="xs" />
    </span>
    <div class="max-w-[min(34rem,86%)] min-w-0 md:max-w-[min(36rem,80%)]">
      <p class="mb-1 flex flex-wrap items-baseline gap-x-1.5 text-caption text-muted max-md:hidden" :title="automatic ? t('inbox.automaticHint') : undefined">
        <span class="font-semibold text-ink" dir="auto" :data-automatic="automatic || undefined">{{ who }}</span>
        <span>· <time :datetime="message.created_at">{{ time }}</time></span>
        <span v-if="view.kind === 'template'">· {{ t('inbox.kind.template') }}</span>
        <span v-if="out && !sending" :class="failed ? 'font-medium text-danger' : ''">· {{ statusLabel }}</span>
        <UiSpinner v-if="sending" :size="12" />
      </p>
      <div
        class="rounded-card border px-3 py-2 leading-relaxed"
        :class="[
          out ? 'border-indigo/20 bg-surface-selected' : 'border-line bg-surface',
          failed ? 'border-danger' : '',
          sending ? 'opacity-70' : '',
        ]"
      >
        <p v-if="automatic" class="mb-0.5 text-caption font-semibold text-indigo md:hidden">{{ t('inbox.automatic') }}</p>
        <p v-if="view.kind === 'template' && view.template" class="mb-0.5 flex items-center gap-1.5 text-caption font-medium text-indigo">
          <UiIcon name="rules" :size="13" /><span dir="ltr">{{ view.template }}</span>
        </p>
        <MessageAttachment v-if="message.attachment" :file="message.attachment" />
        <p v-else-if="view.kind !== 'text' && view.kind !== 'buttons' && view.kind !== 'template' && view.kind !== 'reply'" class="flex items-center gap-2 text-muted">
          <UiIcon :name="view.kind === 'location' ? 'globe' : 'clip'" :size="15" />{{ t(`inbox.kind.${view.kind}`) }}
        </p>
        <p v-if="view.kind === 'reply'" class="mb-0.5 text-caption font-medium text-indigo">{{ t('inbox.kind.reply') }}</p>
        <p v-if="view.text || view.caption" class="break-words whitespace-pre-wrap" dir="auto">{{ view.text ?? view.caption }}</p>
        <div v-if="view.buttons.length" class="mt-2 flex flex-wrap gap-1.5">
          <span v-for="b in view.buttons" :key="b" class="rounded-control border border-outline bg-surface px-2.5 py-0.5 text-caption font-medium" dir="auto">{{ b }}</span>
        </div>
        <p class="mt-0.5 flex items-center gap-1.5 text-caption text-muted md:hidden">
          <time :datetime="message.created_at">{{ time }}</time>
          <template v-if="out">
            <UiSpinner v-if="sending" :size="12" />
            <span v-else :class="failed ? 'font-medium text-danger' : ''">· {{ statusLabel }}</span>
          </template>
        </p>
      </div>
      <p v-if="failed" class="mt-1 flex flex-wrap items-center gap-x-3 text-caption text-danger">
        <span class="inline-flex items-center gap-1"><UiIcon name="alert" :size="13" />{{ t('inbox.notSent') }}</span>
        <button v-if="message.local" type="button" class="relative font-semibold underline hit-44" @click="emit('retry', message)">{{ t('inbox.retry') }}</button>
        <button v-if="message.local" type="button" class="relative text-muted underline hit-44" @click="emit('discard', message)">{{ t('inbox.discard') }}</button>
      </p>
    </div>
  </div>
</template>
