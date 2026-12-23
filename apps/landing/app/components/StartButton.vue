<script setup lang="ts">
/** The site's main call to action: opens a WhatsApp chat with Trik (same look as UiButton). */
const props = withDefaults(
  defineProps<{
    context?: string
    variant?: 'primary' | 'light' | 'ghost'
    size?: 'md' | 'lg'
    magnetic?: boolean
    /** The chat bubble before the label (everywhere but the header's small button). */
    chat?: boolean
  }>(),
  { context: undefined, variant: 'primary', size: 'md', magnetic: false, chat: true },
)

const { t } = useI18n()
const { startLink } = useStart()
const link = computed(() => startLink(props.context))
</script>

<template>
  <UiButton
    :to="link.to"
    :variant="variant"
    :size="size"
    :magnetic="magnetic"
    :chat="chat"
    :target="link.external ? '_blank' : undefined"
    :rel="link.external ? 'noopener' : undefined"
  >
    <slot>{{ t('cta.start') }}</slot>
  </UiButton>
</template>
