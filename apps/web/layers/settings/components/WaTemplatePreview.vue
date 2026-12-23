<script setup lang="ts">
import type { TemplatePreview } from '../utils/whatsappTemplates'

/**
 * A template as the customer sees it in WhatsApp: the header, the message with each value shown as its example,
 * the footer and the buttons. The bubble follows the template's language (Arabic reads right to left whatever the
 * app's language). Values without an example stay as {{n}} and are marked.
 */
defineProps<{ preview: TemplatePreview; compact?: boolean }>()
const { t } = useI18n()
const ICON = { quick_reply: null, url: 'externalLink', phone_number: 'phone' } as const
</script>

<template>
  <div class="rounded-card bg-surface-sunken" :class="compact ? 'p-3' : 'p-4'" data-template-preview>
    <div class="max-w-[20rem]" :dir="preview.dir" :lang="preview.dir === 'rtl' ? 'ar' : 'en'">
      <div class="rounded-control rounded-ss-sm border border-line bg-surface px-3 py-2 shadow-sm">
        <template v-if="preview.header">
          <p v-if="preview.header.format === 'text'" class="mb-1 font-semibold break-words">
            <template v-for="(p, i) in preview.header.parts" :key="i"><span v-if="p.variable" class="rounded-sm px-0.5" :class="p.filled ? 'bg-indigo-soft' : 'bg-warning-bg text-warning'">{{ p.text }}</span><template v-else>{{ p.text }}</template></template>
          </p>
          <div v-else class="mb-2 grid h-24 place-items-center rounded-control bg-surface-sunken text-muted" role="img" :aria-label="t(`whatsapp.manager.header.${preview.header.format}`)">
            <span class="flex flex-col items-center gap-1 text-caption"><UiIcon :name="preview.header.format === 'document' ? 'note' : 'eye'" :size="22" />{{ t(`whatsapp.manager.header.${preview.header.format}`) }}</span>
          </div>
        </template>
        <p v-if="preview.body.length" class="text-body leading-relaxed break-words whitespace-pre-wrap">
          <template v-for="(p, i) in preview.body" :key="i"><span v-if="p.variable" class="rounded-sm px-0.5" :class="p.filled ? 'bg-indigo-soft' : 'bg-warning-bg text-warning'">{{ p.text }}</span><template v-else>{{ p.text }}</template></template>
        </p>
        <p v-else class="text-body text-muted">{{ t('whatsapp.manager.preview.empty') }}</p>
        <p v-if="preview.footer" class="mt-1 text-caption break-words text-muted">{{ preview.footer }}</p>
        <p class="mt-0.5 text-end text-muted" dir="ltr" aria-hidden="true">10:24</p>
      </div>
      <ul v-if="preview.buttons.length" class="mt-1 space-y-1">
        <li v-for="(b, i) in preview.buttons" :key="i" class="flex min-h-9 items-center justify-center gap-1.5 rounded-control border border-line bg-surface px-3 py-1.5 text-center text-caption font-semibold text-indigo shadow-sm">
          <UiIcon v-if="ICON[b.type]" :name="ICON[b.type]!" :size="14" /><span class="break-words">{{ b.text }}</span>
        </li>
      </ul>
    </div>
  </div>
</template>
