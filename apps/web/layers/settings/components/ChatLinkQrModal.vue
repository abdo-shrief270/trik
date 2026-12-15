<script setup lang="ts">
import type { components } from '~/types/api'
import { linkQrSvg, qrFileName } from '../utils/chatLinks'

// A chat link's QR code (#139), drawn in the browser. It encodes the link with ?v=q, so scans count apart from clicks.
type ChatLink = components['schemas']['ChatLink']
const props = defineProps<{ link: ChatLink | null }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()

const svg = computed(() => (props.link ? linkQrSvg(props.link.qr_url) : ''))

function save(blob: Blob, name: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
function downloadSvg() {
  if (!props.link) return
  save(new Blob([svg.value], { type: 'image/svg+xml' }), qrFileName(props.link.name, props.link.code, 'svg'))
}
// PNG at 1024 px: drawn from the SVG on a canvas (a blob: image, allowed by the app's CSP)
async function downloadPng() {
  const link = props.link
  if (!link) return
  const url = URL.createObjectURL(new Blob([svg.value], { type: 'image/svg+xml' }))
  try {
    const img = new Image()
    await new Promise<void>((resolve, reject) => {
      img.onload = () => resolve()
      img.onerror = () => reject(new Error('qr'))
      img.src = url
    })
    const canvas = document.createElement('canvas')
    canvas.width = canvas.height = 1024
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new Error('qr')
    ctx.imageSmoothingEnabled = false
    ctx.drawImage(img, 0, 0, 1024, 1024)
    const png = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'))
    if (!png) throw new Error('qr')
    save(png, qrFileName(link.name, link.code, 'png'))
  } catch {
    toast.error(t('chatLinks.qrFailed'))
  } finally {
    URL.revokeObjectURL(url)
  }
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('chatLinks.qrTitle', { name: link?.name ?? '' })">
    <div v-if="link" class="space-y-3 text-center">
      <!-- dark on white in every theme: scanners need the contrast -->
      <!-- eslint-disable-next-line vue/no-v-html -- an SVG we drew ourselves from the link (uqr) -->
      <div role="img" :aria-label="t('chatLinks.qrAlt', { name: link.name })" class="mx-auto w-56 rounded-card border border-line bg-white p-2" data-qr v-html="svg" />
      <p class="truncate text-caption text-muted" dir="ltr">{{ link.qr_url }}</p>
      <p class="text-caption text-muted">{{ t('chatLinks.qrHint') }}</p>
    </div>
    <template #footer>
      <UiButton variant="secondary" @click="downloadSvg"><UiIcon name="download" :size="16" />SVG</UiButton>
      <UiButton @click="downloadPng"><UiIcon name="download" :size="16" />PNG</UiButton>
    </template>
  </UiModal>
</template>
